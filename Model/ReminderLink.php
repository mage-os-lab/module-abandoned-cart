<?php
declare(strict_types=1);

namespace MageOS\AbandonedCart\Model;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;

/**
 * Resolves the cart of a reminder link from its id and token, and records what follows the last reminder.
 *
 * The cart stores a random secret; the cart link carries an HMAC of it and of its expiry under the deployment key,
 * so the secret showing up in the storefront (checkoutConfig.quoteData) is no link. The stop link carries the hash of
 * the address its reminder went to, encrypted under the deployment key, so it does not reveal the address and still
 * opens after a key change: it keeps opting out that address after the cart link expires, after the cart's reminders
 * are credited to a restored cart, and after the cart and its history are deleted.
 */
class ReminderLink
{
    /** Days a cart link works after its reminder is sent. */
    public const CART_LINK_DAYS = 7;

    private const UNSUBSCRIBE_PREFIX = 'unsubscribe:';

    /**
     * @param CartRepositoryInterface $quoteRepository
     * @param ResourceConnection $resource
     * @param EncryptorInterface $encryptor
     */
    public function __construct(
        private readonly CartRepositoryInterface $quoteRepository,
        private readonly ResourceConnection $resource,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    /**
     * Token of the cart link of a cart with the given secret, valid until the $expires timestamp
     *
     * @param int $quoteId
     * @param string $secret
     * @param int $expires
     * @return string
     */
    public function restoreToken(int $quoteId, string $secret, int $expires): string
    {
        return $expires . '.' . $this->encryptor->hash("restore:$quoteId:$secret:$expires");
    }

    /**
     * Token of the stop link of a reminder sent to the e-mail hash, which does not expire
     *
     * @param string $emailHash
     * @return string
     */
    public function unsubscribeToken(string $emailHash): string
    {
        return $this->encryptor->encrypt(self::UNSUBSCRIBE_PREFIX . $emailHash);
    }

    /**
     * Campaign parameters of the cart link of reminder $step, read by analytics tools
     *
     * @param int $step
     * @return array<string,string>
     */
    public function utm(int $step): array
    {
        return ['utm_source' => 'abandoned_cart', 'utm_medium' => 'email', 'utm_campaign' => 'reminder_' . $step];
    }

    /**
     * Campaign parameters of a followed link, to pass on to the cart page where the analytics script runs
     *
     * @param array<mixed> $params
     * @return array<string,string>
     */
    public function utmFrom(array $params): array
    {
        return array_filter(
            array_intersect_key($params, $this->utm(0)),
            fn ($value) => is_string($value) && preg_match('/^[\w.-]{1,64}$/', $value)
        );
    }

    /**
     * Key of an e-mail address in the opt-out and reminder tables, so they hold no address in clear
     *
     * @param string $email
     * @return string
     */
    public function emailHash(string $email): string
    {
        return hash('sha256', mb_strtolower(trim($email)));
    }

    /**
     * Cart of the cart link, or null when the id is unknown or the token does not match or has expired
     *
     * @param RequestInterface $request
     * @return Quote|null
     */
    public function getQuote(RequestInterface $request): ?Quote
    {
        $token = $this->tokenParam($request);
        if ($token === null) {
            return null;
        }
        $quote = $this->loadQuote((int) $request->getParam('id'));
        $secret = (string) $quote?->getData('abandoned_reminder_token');
        if ($quote === null || $secret === '') {
            return null;
        }
        $quoteId = (int) $quote->getId();
        if (!str_contains($token, '.')) {
            return hash_equals($this->legacyToken($quoteId, $secret), $token)
                && $this->remindedWithin($quoteId, self::CART_LINK_DAYS) ? $quote : null;
        }
        $expires = (int) strtok($token, '.');
        return $expires > time() && hash_equals($this->restoreToken($quoteId, $secret, $expires), $token)
            ? $quote
            : null;
    }

    /**
     * E-mail hash the reminder of the stop link went to, or null when the token does not match
     *
     * A link sent before stop links carried the hash names the cart: its last reminder gives the address, and the
     * link no longer works once that history is gone, moved to a restored cart or deleted with the cart.
     *
     * @param RequestInterface $request
     * @return string|null
     */
    public function getUnsubscribeEmailHash(RequestInterface $request): ?string
    {
        $token = $this->tokenParam($request);
        if ($token === null) {
            return null;
        }
        if (str_contains($token, ':')) {
            return $this->decryptEmailHash($token);
        }
        $quoteId = (int) $request->getParam('id');
        $secret = (string) $this->loadQuote($quoteId)?->getData('abandoned_reminder_token');
        return $secret !== '' && hash_equals($this->legacyToken($quoteId, $secret), $token)
            ? $this->lastEmailHash($quoteId)
            : null;
    }

    /**
     * E-mail hash the cart's last reminder was sent to, null for a cart reminded before 1.3.0
     *
     * @param int $quoteId
     * @return string|null
     */
    public function lastEmailHash(int $quoteId): ?string
    {
        $connection = $this->resource->getConnection();
        $hash = $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('mageos_abandoned_cart_reminder'), ['email_hash'])
                ->where('quote_id = ?', $quoteId)
                ->where('email_hash IS NOT NULL')
                ->order('entity_id DESC')
                ->limit(1)
        );
        return $hash ? (string) $hash : null;
    }

    /**
     * Number (1, 2 or 3) of the cart's last reminder, 0 when none is recorded
     *
     * @param int $quoteId
     * @return int
     */
    public function lastStep(int $quoteId): int
    {
        $connection = $this->resource->getConnection();
        return (int) $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('mageos_abandoned_cart_reminder'), ['step'])
                ->where('quote_id = ?', $quoteId)
                ->order('entity_id DESC')
                ->limit(1)
        );
    }

    /**
     * Stop the cart reminders to an e-mail hash
     *
     * @param string $emailHash
     */
    public function optOut(string $emailHash): void
    {
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName('mageos_abandoned_cart_optout'),
            ['email_hash' => $emailHash],
            ['email_hash']
        );
    }

    /**
     * Record on the cart's last reminder that its link was followed, the first time only
     *
     * @param int $quoteId
     */
    public function recordClick(int $quoteId): void
    {
        $this->updateLastReminder($quoteId, ['clicked_at' => gmdate('Y-m-d H:i:s')], ['clicked_at IS NULL']);
    }

    /**
     * Record on the cart's last reminder the order placed from the cart, if within $withinDays days of it
     *
     * @param int $quoteId
     * @param int $orderId
     * @param float $baseTotal
     * @param int $withinDays attribution window; 0 credits the order however late it comes
     */
    public function recordOrder(int $quoteId, int $orderId, float $baseTotal, int $withinDays = 0): void
    {
        $this->updateLastReminder(
            $quoteId,
            ['order_id' => $orderId, 'base_order_total' => $baseTotal],
            $withinDays > 0 ? ['sent_at >= ?' => gmdate('Y-m-d H:i:s', time() - $withinDays * 86400)] : []
        );
    }

    /**
     * Credit the reminders of a cart to the cart its items were restored into
     *
     * @param int $fromQuoteId
     * @param int $toQuoteId
     */
    public function moveReminders(int $fromQuoteId, int $toQuoteId): void
    {
        $this->resource->getConnection()->update(
            $this->resource->getTableName('mageos_abandoned_cart_reminder'),
            ['quote_id' => $toQuoteId],
            ['quote_id = ?' => $fromQuoteId]
        );
    }

    /**
     * Token of both links of the reminders sent before cart links expired, which has no expiry
     *
     * @param int $quoteId
     * @param string $secret
     * @return string
     */
    private function legacyToken(int $quoteId, string $secret): string
    {
        return $this->encryptor->hash($quoteId . ':' . $secret);
    }

    /**
     * E-mail hash in an encrypted stop link token, null when it does not decrypt to one
     *
     * Only the authenticated cipher is accepted: older ciphers the encryptor still reads would decrypt a forged token
     * to noise without failing.
     *
     * @param string $token
     * @return string|null
     */
    private function decryptEmailHash(string $token): ?string
    {
        if (!preg_match('#^\d+:' . Encryptor::CIPHER_AEAD_CHACHA20POLY1305 . ':[A-Za-z0-9+/]+={0,2}$#', $token)) {
            return null;
        }
        $pattern = '/^' . self::UNSUBSCRIBE_PREFIX . '([0-9a-f]{64})$/';
        return preg_match($pattern, $this->encryptor->decrypt($token), $match) ? $match[1] : null;
    }

    /**
     * Token parameter of the link, null when missing or not a string
     *
     * @param RequestInterface $request
     * @return string|null
     */
    private function tokenParam(RequestInterface $request): ?string
    {
        $token = $request->getParam('token');
        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * Cart by id, null when it does not exist (any more)
     *
     * @param int $quoteId
     * @return Quote|null
     */
    private function loadQuote(int $quoteId): ?Quote
    {
        try {
            /** @var Quote $quote */
            $quote = $this->quoteRepository->get($quoteId);
            return $quote;
        } catch (NoSuchEntityException) {
            return null;
        }
    }

    /**
     * Whether the cart got a reminder within the last $days days
     *
     * @param int $quoteId
     * @param int $days
     * @return bool
     */
    private function remindedWithin(int $quoteId, int $days): bool
    {
        $connection = $this->resource->getConnection();
        return (bool) $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('mageos_abandoned_cart_reminder'), [new Expression('1')])
                ->where('quote_id = ?', $quoteId)
                ->where('sent_at > ?', gmdate('Y-m-d H:i:s', time() - $days * 86400))
                ->limit(1)
        );
    }

    /**
     * Update the last reminder sent for the cart, the one the visitor acts on
     *
     * @param int $quoteId
     * @param array<string,mixed> $data
     * @param array<int|string,mixed> $conditions further conditions on that reminder, as for AdapterInterface::update
     */
    private function updateLastReminder(int $quoteId, array $data, array $conditions = []): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('mageos_abandoned_cart_reminder');
        $id = $connection->fetchOne(
            $connection->select()->from($table, ['MAX(entity_id)'])->where('quote_id = ?', $quoteId)
        );
        if ($id) {
            $connection->update($table, $data, ['entity_id = ?' => (int) $id] + $conditions);
        }
    }
}
