<?php
declare(strict_types=1);

namespace MageOS\AbandonedCart\Test\Unit;

use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * Tests that the tables are indexed for the queries of the report.
 */
class SchemaTest extends TestCase
{
    /**
     * The history joins each reminder to its "no coupon" issue on cart, reminder and reason: an index serves it, and
     * the whitelist declares it.
     */
    public function testHistoryJoinOnIssuesIsIndexed(): void
    {
        $schema = new SimpleXMLElement((string) file_get_contents(__DIR__ . '/../../etc/db_schema.xml'));
        $indexes = [];
        foreach ($schema->xpath('//table[@name="mageos_abandoned_cart_issue"]/index') ?: [] as $index) {
            $columns = [];
            foreach ($index->column as $column) {
                $columns[] = (string) $column['name'];
            }
            $indexes[(string) $index['referenceId']] = $columns;
        }
        $this->assertContains(['quote_id', 'step', 'reason'], $indexes);

        $whitelist = json_decode((string) file_get_contents(__DIR__ . '/../../etc/db_schema_whitelist.json'), true);
        foreach (array_keys($indexes) as $referenceId) {
            $this->assertTrue($whitelist['mageos_abandoned_cart_issue']['index'][$referenceId] ?? false, $referenceId);
        }
    }
}
