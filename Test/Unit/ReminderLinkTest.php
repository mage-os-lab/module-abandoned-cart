<?php
declare(strict_types=1);

namespace MageOS\AbandonedCart\Test\Unit;

use MageOS\AbandonedCart\Model\ReminderLink;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Tests the campaign parameters of the cart link, and which tokens open the cart and stop links.
 */
class ReminderLinkTest extends TestCase
{
    private const SECRET = 'cart-secret';
    private const EMAIL_HASH = 'a1b2c3';

    /**
     * The cart link of a reminder names the reminder as its campaign.
     */
    public function testCampaignNamesTheReminder(): void
    {
        $this->assertSame(
            ['utm_source' => 'abandoned_cart', 'utm_medium' => 'email', 'utm_campaign' => 'reminder_2'],
            $this->link()->utm(2)
        );
    }

    /**
     * Only plain campaign parameters of a followed link go on to the cart page.
     */
    public function testOnlyPlainCampaignParametersAreForwarded(): void
    {
        $this->assertSame(
            ['utm_source' => 'abandoned_cart', 'utm_campaign' => 'reminder_3'],
            $this->link()->utmFrom([
                'id' => '12',
                'token' => 'secret',
                'utm_source' => 'abandoned_cart',
                'utm_medium' => ['array'],
                'utm_campaign' => 'reminder_3',
                'utm_term' => 'not ours',
            ])
        );
        $this->assertSame([], $this->link()->utmFrom(['utm_source' => 'x" onload="y', 'utm_medium' => '']));
    }

    /**
     * A cart link opens the cart until its expiry, and not after, nor with its expiry altered.
     */
    public function testCartLinkExpires(): void
    {
        $link = $this->link();
        $valid = $link->restoreToken(7, self::SECRET, time() + 60);
        $this->assertNotNull($link->getQuote($this->request($valid)));

        $this->assertNull($link->getQuote($this->request($link->restoreToken(7, self::SECRET, time() - 1))));
        $altered = (time() + 86400) . strstr($valid, '.');
        $this->assertNull($link->getQuote($this->request($altered)));
    }

    /**
     * A link sent before expiring tokens existed opens the cart only while the cart's last reminder is recent.
     */
    public function testLegacyCartLinkWorksOnlyAfterARecentReminder(): void
    {
        $legacy = $this->hmac('7:' . self::SECRET);
        $this->assertNotNull($this->link(recentReminder: true)->getQuote($this->request($legacy)));
        $this->assertNull($this->link(recentReminder: false)->getQuote($this->request($legacy)));
    }

    /**
     * The stop link's token opens no cart, and the cart link's token stops nothing.
     */
    public function testEachTokenOpensOnlyItsLink(): void
    {
        $link = $this->link();
        $this->assertNull($link->getQuote($this->request($link->unsubscribeToken(self::EMAIL_HASH))));
        $this->assertNull(
            $link->getUnsubscribeEmailHash($this->request($link->restoreToken(7, self::SECRET, time() + 60)))
        );
    }

    /**
     * The stop link gives its signed address without the cart nor its history; another address under its signature
     * gives nothing.
     */
    public function testStopLinkCarriesItsAddress(): void
    {
        $link = $this->link(cartExists: false, recentReminder: false);
        $token = $link->unsubscribeToken(self::EMAIL_HASH);
        $this->assertSame(self::EMAIL_HASH, $link->getUnsubscribeEmailHash($this->request($token)));
        $this->assertNull($link->getUnsubscribeEmailHash($this->request('d4e5f6' . strstr($token, '.'))));
    }

    /**
     * An old stop link (token of the cart secret) gives the cart's last reminded address, nothing without it.
     */
    public function testLegacyStopLinkNeedsTheCartHistory(): void
    {
        $legacy = $this->hmac('7:' . self::SECRET);
        $this->assertSame(self::EMAIL_HASH, $this->link()->getUnsubscribeEmailHash($this->request($legacy)));
        $this->assertNull($this->link(recentReminder: false)->getUnsubscribeEmailHash($this->request($legacy)));
        $this->assertNull($this->link(cartExists: false)->getUnsubscribeEmailHash($this->request($legacy)));
    }

    /**
     * Request of a link of cart 7 with the token
     *
     * @param string $token
     * @return RequestInterface
     */
    private function request(string $token): RequestInterface
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnMap([['id', null, '7'], ['token', null, $token]]);
        return $request;
    }

    /**
     * HMAC as the encryptor computes it, under a test key
     *
     * @param string $data
     * @return string
     */
    private function hmac(string $data): string
    {
        return hash_hmac('sha256', $data, 'deployment-key');
    }

    /**
     * Reminder link service over cart 7, with the given secret
     *
     * @param bool $cartExists
     * @param bool $recentReminder whether cart 7 got a reminder within the cart link lifetime, sent to EMAIL_HASH
     * @return ReminderLink
     */
    private function link(bool $cartExists = true, bool $recentReminder = true): ReminderLink
    {
        $quote = (new ReflectionClass(Quote::class))->newInstanceWithoutConstructor();
        $quote->setData(['id' => 7, 'abandoned_reminder_token' => self::SECRET]);
        $quotes = $this->createStub(CartRepositoryInterface::class);
        if ($cartExists) {
            $quotes->method('get')->willReturn($quote);
        } else {
            $quotes->method('get')->willThrowException(new NoSuchEntityException());
        }
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturn($recentReminder ? self::EMAIL_HASH : false);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('hash')->willReturnCallback(fn (string $data) => $this->hmac($data));
        return new ReminderLink($quotes, $resource, $encryptor);
    }
}
