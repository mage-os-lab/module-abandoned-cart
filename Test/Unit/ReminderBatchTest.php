<?php
declare(strict_types=1);

namespace MageOS\AbandonedCart\Test\Unit;

use MageOS\AbandonedCart\Cron\SendReminders;
use MageOS\AbandonedCart\Model\ReminderCoupon;
use MageOS\AbandonedCart\Model\ReminderLink;
use MageOS\AbandonedCart\Model\Source\Recipients;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote\Collection;
use Magento\Quote\Model\ResourceModel\Quote\CollectionFactory;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use Magento\Framework\Code\Generator\Io;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\TestFramework\Unit\Autoloader\FactoryGenerator;
use Magento\Framework\TestFramework\Unit\Autoloader\GeneratedClassesAutoloader;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionProperty;

/**
 * Tests how a run of the reminder cron walks through the due carts, and which carts may get a coupon.
 */
class ReminderBatchTest extends TestCase
{
    /**
     * Generate the collection factories as Magento's unit test framework does: there is no generated/ folder here.
     */
    public static function setUpBeforeClass(): void
    {
        $io = new Io(new File(), sys_get_temp_dir() . '/mageos-abandoned-cart-generated');
        $loader = new GeneratedClassesAutoloader([new FactoryGenerator()], $io);
        spl_autoload_register(static function (string $class) use ($loader): void {
            $loader->load($class);
        });
    }

    /**
     * A full batch is followed by the next one in the same run, and each cart gets an emulation of its own: the
     * e-mail template ends the emulation it shares with the cron once it has rendered.
     */
    public function testRunTakesTheNextBatchAndEmulatesEachCart(): void
    {
        $batches = [$this->quotes(200), $this->quotes(3), []];
        $collections = array_map(fn (array $quotes) => $this->collection($quotes), $batches);
        $factory = $this->createMock(CollectionFactory::class);
        $factory->expects($this->exactly(2))->method('create')->willReturnOnConsecutiveCalls(...$collections);

        $emulation = $this->createMock(Emulation::class);
        $emulation->expects($this->exactly(203))->method('startEnvironmentEmulation');
        $emulation->expects($this->exactly(203))->method('stopEnvironmentEmulation');

        $this->cron(['general/enabled' => '1', 'reminder1/delay_hours' => '24'], $factory, $emulation)->execute();
    }

    /**
     * When every cart is reminded, a guest's address is unverified: its reminder carries no coupon, a customer's does.
     */
    public function testGuestGetsNoCouponWhenEveryCartIsReminded(): void
    {
        $settings = ['general/recipients' => Recipients::ALL];
        $cron = $this->cron($settings);
        $this->assertSame(0, $cron->couponRuleId($this->cart(null), 1, 1));
        $this->assertSame(9, $cron->couponRuleId($this->cart(5), 1, 1));

        $subscribersOnly = $this->cron(['general/recipients' => Recipients::SUBSCRIBERS]);
        $this->assertSame(9, $subscribersOnly->couponRuleId($this->cart(null), 1, 1));
    }

    /**
     * Cron with the given website settings, every reminder's coupon rule being 9
     *
     * @param array<string, string> $settings paths under mageos_abandoned_cart/
     * @param CollectionFactory|null $factory
     * @param Emulation|null $emulation
     * @return SendReminders
     */
    private function cron(
        array $settings,
        ?CollectionFactory $factory = null,
        ?Emulation $emulation = null
    ): SendReminders {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(
            fn (string $path) => $settings[substr($path, strlen('mageos_abandoned_cart/'))] ?? null
        );
        $coupon = $this->createStub(ReminderCoupon::class);
        $coupon->method('ruleId')->willReturn(9);
        $website = $this->createStub(Website::class);
        $website->method('getId')->willReturn(1);
        $stores = [];
        foreach ([1, 2] as $storeId) {
            $stores[$storeId] = $this->createStub(Store::class);
            $stores[$storeId]->method('getWebsiteId')->willReturn(1);
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getWebsites')->willReturn([$website]);
        $storeManager->method('getStores')->willReturn($stores);

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->select());
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $cron = (new ReflectionClass(SendReminders::class))->newInstanceWithoutConstructor();
        $dependencies = [
            'quoteCollection' => $factory ?? $this->createStub(CollectionFactory::class),
            'config' => $config,
            'logger' => $this->createStub(LoggerInterface::class),
            'storeManager' => $storeManager,
            'emulation' => $emulation ?? $this->createStub(Emulation::class),
            'resource' => $resource,
            'reminderLink' => new ReminderLink(
                $this->createStub(CartRepositoryInterface::class),
                $resource,
                $this->createConfiguredStub(EncryptorInterface::class, ['hash' => 'token', 'encrypt' => '0:3:token'])
            ),
            'coupon' => $coupon,
        ];
        // Reflection may initialize readonly properties from outside their class.
        foreach ($dependencies as $name => $value) {
            (new ReflectionProperty(SendReminders::class, $name))->setValue($cron, $value);
        }
        return $cron;
    }

    /**
     * Collection of due carts that returns the given carts
     *
     * @param Quote[] $quotes
     * @return Collection
     */
    private function collection(array $quotes): Collection
    {
        $collection = $this->createStub(Collection::class);
        foreach (['addFieldToFilter', 'setOrder', 'setPageSize'] as $method) {
            $collection->method($method)->willReturnSelf();
        }
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->select());
        $connection->method('quoteInto')->willReturnArgument(0);
        $collection->method('getConnection')->willReturn($connection);
        $collection->method('getSelect')->willReturn($this->select());
        $collection->method('getTable')->willReturnArgument(0);
        $collection->method('getMainTable')->willReturn('quote');
        $collection->method('getItems')->willReturn($quotes);
        return $collection;
    }

    /**
     * Select stub whose building methods return itself
     *
     * @return Select
     */
    private function select(): Select
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'order', 'limit', 'reset', 'columns', 'join'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        return $select;
    }

    /**
     * Carts with nothing for sale, half in store view 1 and half in store view 2
     *
     * @param int $count
     * @return Quote[]
     */
    private function quotes(int $count): array
    {
        $quotes = [];
        for ($id = 1; $id <= $count; $id++) {
            $quotes[] = $this->quote($id, $id % 2 + 1);
        }
        return $quotes;
    }

    /**
     * Cart of website 1 with nothing for sale
     *
     * @param int $id
     * @param int $storeId
     * @return Quote
     */
    private function quote(int $id, int $storeId): Quote
    {
        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn(1);
        $quote = $this->createStub(Quote::class);
        $quote->method('getId')->willReturn($id);
        $quote->method('getStoreId')->willReturn($storeId);
        $quote->method('getStore')->willReturn($store);
        $quote->method('getAllVisibleItems')->willReturn([]);
        $quote->method('getData')->willReturnMap([
            ['abandoned_reminder_token', null, 'secret'],
            ['reminder_email', null, 'guest@example.com'],
            ['updated_at', null, '2026-11-01 10:00:00'],
        ]);
        return $quote;
    }

    /**
     * Cart of a customer, or of a guest when $customerId is null
     *
     * @param int|null $customerId
     * @return Quote
     */
    private function cart(?int $customerId): Quote
    {
        $quote = (new ReflectionClass(Quote::class))->newInstanceWithoutConstructor();
        $quote->setData(['customer_id' => $customerId]);
        return $quote;
    }
}
