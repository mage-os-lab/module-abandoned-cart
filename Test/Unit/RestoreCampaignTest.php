<?php
declare(strict_types=1);

namespace MageOS\AbandonedCart\Test\Unit;

use MageOS\AbandonedCart\Controller\Reminder\Restore;
use MageOS\AbandonedCart\Model\ReminderLink;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Page\Config as PageConfig;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Tests the campaign parameters the cart link carries to the cart page, and that opening the link changes nothing.
 */
class RestoreCampaignTest extends TestCase
{
    /**
     * @var int Rows updates made through the reminder link service (click recorded)
     */
    private int $updates = 0;

    /**
     * @var string|null Path of the last redirect
     */
    private ?string $path = null;

    /**
     * Behind Varnish the link reaches Magento without its utm_* parameters: the cart page still gets those of the
     * reminder the link belongs to.
     */
    public function testCampaignOfTheReminderFollowsWithoutIncomingParameters(): void
    {
        $this->assertSame(
            ['utm_source' => 'abandoned_cart', 'utm_medium' => 'email', 'utm_campaign' => 'reminder_2'],
            $this->cartPageQuery(true, [])
        );
        $this->assertSame(1, $this->updates, 'The POST records the click.');
    }

    /**
     * A link that still carries its parameters (no Varnish) gives the same cart page.
     */
    public function testIncomingParametersChangeNothing(): void
    {
        $this->assertSame(
            ['utm_source' => 'abandoned_cart', 'utm_medium' => 'email', 'utm_campaign' => 'reminder_2'],
            $this->cartPageQuery(true, $this->link()->utm(2))
        );
    }

    /**
     * With the setting off, the cart page gets no campaign of its own.
     */
    public function testNoCampaignWhenTheSettingIsOff(): void
    {
        $this->assertSame([], $this->cartPageQuery(false, []));
    }

    /**
     * Opening the link (GET, as a mail scanner does) shows the restore button: no click recorded, no redirect.
     */
    public function testGetOnlyShowsThePage(): void
    {
        $this->assertNull($this->cartPageQuery(true, [], false));
        $this->assertSame(0, $this->updates);
    }

    /**
     * A customer's cart link opened where nobody is signed in leads to the sign-in page, then back to the cart.
     */
    public function testCustomerCartLinkAsksToSignIn(): void
    {
        $customerSession = $this->createMock(CustomerSession::class);
        $customerSession->method('isLoggedIn')->willReturn(false);
        $customerSession->expects($this->once())->method('setBeforeAuthUrl')
            ->with('checkout/cart?utm_campaign=reminder_2');

        $this->cartPageQuery(true, [], true, $customerSession);

        $this->assertSame('customer/account/login', $this->path);
    }

    /**
     * Query of the cart page the link of reminder 2 of a customer cart redirects to, signed in by default
     *
     * @param bool $utmEnabled
     * @param array<string, string> $incomingUtm
     * @param bool $isPost
     * @param CustomerSession|null $customerSession
     * @return array<string, string>|null null when no redirect was made
     */
    private function cartPageQuery(
        bool $utmEnabled,
        array $incomingUtm,
        bool $isPost = true,
        ?CustomerSession $customerSession = null
    ): ?array {
        if ($customerSession === null) {
            $customerSession = $this->createStub(CustomerSession::class);
            $customerSession->method('isLoggedIn')->willReturn(true);
        }
        $quote = (new ReflectionClass(Quote::class))->newInstanceWithoutConstructor();
        $quote->setData([
            'id' => 7,
            'store_id' => 1,
            'is_active' => 1,
            'customer_id' => 5,
            'abandoned_reminder_token' => 'secret',
        ]);
        $quotes = $this->createStub(CartRepositoryInterface::class);
        $quotes->method('get')->willReturn($quote);

        $request = $this->createStub(Http::class);
        $request->method('isPost')->willReturn($isPost);
        $params = ['id' => '7', 'token' => 'token'] + $incomingUtm;
        $request->method('getParam')->willReturnCallback(fn (string $key) => $params[$key] ?? null);
        $request->method('getParams')->willReturn($params);

        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn($utmEnabled);
        $config->method('getValue')->willReturn($utmEnabled ? '1' : '0');

        $query = null;
        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setPath')->willReturnCallback(
            function (string $path, array $params = []) use (&$query, $redirect) {
                $this->path = $path;
                $query = $params['_query'] ?? [];
                return $redirect;
            }
        );
        $redirects = $this->createStub(RedirectFactory::class);
        $redirects->method('create')->willReturn($redirect);
        $pages = $this->createStub(PageFactory::class);
        $pageConfig = $this->createStub(PageConfig::class);
        $pageConfig->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createStub(Page::class);
        $page->method('getConfig')->willReturn($pageConfig);
        $pages->method('create')->willReturn($page);
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(
            fn (string $path, array $params) => $path . '?utm_campaign=' . ($params['_query']['utm_campaign'] ?? '')
        );

        (new Restore(
            $request,
            $this->link($quotes),
            $this->createStub(CheckoutSession::class),
            $customerSession,
            $quotes,
            $this->createStub(ManagerInterface::class),
            $redirects,
            $config,
            $pages,
            $url
        ))->execute();
        return $query;
    }

    /**
     * Reminder link service whose last reminder of any cart is reminder 2 and whose token of any cart is "token"
     *
     * @param CartRepositoryInterface|null $quotes
     * @return ReminderLink
     */
    private function link(?CartRepositoryInterface $quotes = null): ReminderLink
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturn('2');
        $connection->method('update')->willReturnCallback(function () {
            return ++$this->updates;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('hash')->willReturn('token');
        return new ReminderLink($quotes ?? $this->createStub(CartRepositoryInterface::class), $resource, $encryptor);
    }
}
