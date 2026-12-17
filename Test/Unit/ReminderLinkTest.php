<?php
declare(strict_types=1);

namespace MageOS\AbandonedCart\Test\Unit;

use MageOS\AbandonedCart\Model\ReminderLink;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Encryption\KeyValidator;
use Magento\Framework\Math\Random;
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
    private const EMAIL_HASH = 'a3c9ed4d4c4d6b0b0e9b3a3b1d4c9f1e2a5b8c7d6e5f4a3b2c1d0e9f8a7b6c5d';
    private const KEY = 'abcdefghijklmnopqrstuvwxyz012345';
    private const NEW_KEY = '543210zyxwvutsrqponmlkjihgfedcba';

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
     * The stop link gives its address without the cart nor its history, and does not show it; an altered token, or
     * another value encrypted under the key, gives nothing.
     */
    public function testStopLinkCarriesItsAddressEncrypted(): void
    {
        $link = $this->link(cartExists: false, recentReminder: false);
        $token = $link->unsubscribeToken(self::EMAIL_HASH);
        $this->assertStringNotContainsString(self::EMAIL_HASH, $token);
        $this->assertSame(self::EMAIL_HASH, $link->getUnsubscribeEmailHash($this->request($token)));

        $payload = base64_decode(substr($token, 4));
        $altered = substr($token, 0, 4) . base64_encode(substr($payload, 0, -1) . chr(ord(substr($payload, -1)) ^ 1));
        $this->assertNull($link->getUnsubscribeEmailHash($this->request($altered)));
        $foreign = $this->encryptor()->encrypt(self::EMAIL_HASH);
        $this->assertNull($link->getUnsubscribeEmailHash($this->request($foreign)));
    }

    /**
     * Stop links keep working after the deployment key is changed, which keeps the old key to read them.
     */
    public function testStopLinkSurvivesAKeyChange(): void
    {
        $token = $this->link()->unsubscribeToken(self::EMAIL_HASH);
        $changed = $this->link(encryptor: $this->encryptor(self::KEY . "\n" . self::NEW_KEY));
        $this->assertSame(self::EMAIL_HASH, $changed->getUnsubscribeEmailHash($this->request($token)));
        $this->assertNull(
            $this->link(encryptor: $this->encryptor(self::NEW_KEY))->getUnsubscribeEmailHash($this->request($token))
        );
    }

    /**
     * A token in an unauthenticated cipher the encryptor still reads is refused, whatever it decrypts to.
     */
    public function testStopLinkRefusesOldCiphers(): void
    {
        $rijndael = '0:2:' . base64_encode(self::EMAIL_HASH);
        $this->assertNull($this->link()->getUnsubscribeEmailHash($this->request($rijndael)));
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
        return $this->encryptor()->hash($data);
    }

    /**
     * Encryptor of a deployment with the given keys, one per line, the last one current
     *
     * @param string $keys
     * @return Encryptor
     */
    private function encryptor(string $keys = self::KEY): Encryptor
    {
        $config = $this->createStub(DeploymentConfig::class);
        $config->method('get')->willReturn($keys);
        return new Encryptor(new Random(), $config, new KeyValidator());
    }

    /**
     * Reminder link service over cart 7, with the given secret
     *
     * @param bool $cartExists
     * @param bool $recentReminder whether cart 7 got a reminder within the cart link lifetime, sent to EMAIL_HASH
     * @param Encryptor|null $encryptor
     * @return ReminderLink
     */
    private function link(
        bool $cartExists = true,
        bool $recentReminder = true,
        ?Encryptor $encryptor = null
    ): ReminderLink {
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
        return new ReminderLink($quotes, $resource, $encryptor ?? $this->encryptor());
    }
}
