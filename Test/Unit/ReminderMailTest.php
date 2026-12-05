<?php
declare(strict_types=1);

namespace MageOS\AbandonedCart\Test\Unit;

use MageOS\AbandonedCart\Model\ReminderLink;
use MageOS\AbandonedCart\Model\ReminderMail;
use Magento\Catalog\Helper\Image;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Url;
use Magento\Store\Model\App\Emulation;
use Magento\Framework\Code\Generator\Io;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\TestFramework\Unit\Autoloader\FactoryGenerator;
use Magento\Framework\TestFramework\Unit\Autoloader\GeneratedClassesAutoloader;
use PHPUnit\Framework\TestCase;

/**
 * Tests the sample products of the test e-mail.
 */
class ReminderMailTest extends TestCase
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
     * The sample products load the image attributes the themes use for the cart thumbnail (small_image in Luma and
     * Hyvä), so the test e-mail shows the product photos as the real reminders do, not placeholders.
     */
    public function testSampleProductsLoadTheirImages(): void
    {
        $selected = [];
        $collection = $this->createStub(Collection::class);
        foreach (['addStoreFilter', 'addAttributeToFilter', 'setPageSize'] as $method) {
            $collection->method($method)->willReturnSelf();
        }
        $collection->method('addAttributeToSelect')->willReturnCallback(
            function (array $attributes) use (&$selected, $collection) {
                $selected = $attributes;
                return $collection;
            }
        );
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $products = $this->createStub(CollectionFactory::class);
        $products->method('create')->willReturn($collection);

        $mail = new ReminderMail(
            $this->createStub(TransportBuilder::class),
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(Emulation::class),
            $products,
            $this->createStub(Visibility::class),
            $this->createStub(Image::class),
            $this->createStub(PriceCurrencyInterface::class),
            $this->createStub(Escaper::class),
            $this->createStub(Url::class),
            $this->createStub(ReminderLink::class)
        );
        try {
            $mail->sendTest(1, 1, 'admin@example.com');
        } catch (LocalizedException) {
            // No sample product in this stub store: only the attributes asked for matter here.
        }

        $this->assertContains('small_image', $selected);
        $this->assertContains('thumbnail', $selected);
        $this->assertContains('image', $selected);
    }
}
