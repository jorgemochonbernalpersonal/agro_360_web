<?php

namespace Tests\Unit\Services\InventoryAudit;

use App\Services\InventoryAudit\ReadOnlyGrants;
use App\Services\InventoryAudit\UnauthorizedAuditEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReadOnlyGrantsTest extends TestCase
{
    public function test_a_select_only_account_on_the_authorised_database_passes(): void
    {
        ReadOnlyGrants::assertOnlyReads([
            "GRANT USAGE ON *.* TO `audit_ro`@`%` IDENTIFIED BY PASSWORD '*ABC'",
            'GRANT SELECT ON `audit\\_lab\\_copy`.* TO `audit_ro`@`%`',
        ], 'audit_lab_copy');
        ReadOnlyGrants::assertOnlyReads(['GRANT SELECT ON `audit\\_lab\\_copy`.`invoices` TO `u`@`%`'], 'audit_lab_copy');

        $this->addToAssertionCount(1);
    }

    /** @return array<string, array{list<string>}> */
    public static function rejected(): array
    {
        return [
            'insert' => [['GRANT SELECT, INSERT ON `audit\\_lab\\_copy`.* TO `u`@`%`']],
            'update only' => [['GRANT SELECT ON `audit\\_lab\\_copy`.* TO `u`@`%`', 'GRANT UPDATE ON `audit\\_lab\\_copy`.* TO `u`@`%`']],
            'all privileges' => [['GRANT ALL PRIVILEGES ON `audit\\_lab\\_copy`.* TO `u`@`%`']],
            'global select' => [['GRANT SELECT ON *.* TO `u`@`%`']],
            'other database' => [['GRANT SELECT ON `audit\\_lab\\_other`.* TO `u`@`%`']],
            'unescaped underscore is a wildcard' => [['GRANT SELECT ON `audit_lab_copy`.* TO `u`@`%`']],
            'wildcard database' => [['GRANT SELECT ON `audit%`.* TO `u`@`%`']],
            'grant option' => [['GRANT SELECT ON `audit\\_lab\\_copy`.* TO `u`@`%` WITH GRANT OPTION']],
            'grant option followed by limits' => [['GRANT SELECT ON `audit\\_lab\\_copy`.* TO `u`@`%` WITH GRANT OPTION MAX_USER_CONNECTIONS 5']],
            'unquoted database' => [['GRANT SELECT ON audit_lab_copy.* TO `u`@`%`']],
            'execute on a routine' => [['GRANT SELECT ON `audit\\_lab\\_copy`.* TO `u`@`%`', 'GRANT EXECUTE ON PROCEDURE `audit\\_lab\\_copy`.`p` TO `u`@`%`']],
            'create temporary tables' => [['GRANT SELECT, CREATE TEMPORARY TABLES ON `audit\\_lab\\_copy`.* TO `u`@`%`']],
            'unknown multi-line representation' => [['GRANT SELECT ON `audit\\_lab\\_copy`.*', 'TO `u`@`%`']],
            'role' => [['GRANT `reader` TO `u`@`%`', 'GRANT SELECT ON `audit\\_lab\\_copy`.* TO `u`@`%`']],
            'proxy' => [['GRANT PROXY ON `root`@`%` TO `u`@`%`', 'GRANT SELECT ON `audit\\_lab\\_copy`.* TO `u`@`%`']],
            'usage only' => [['GRANT USAGE ON *.* TO `u`@`%`']],
            'nothing' => [[]],
            'garbage' => [['esto no es un permiso']],
            'file privilege' => [['GRANT SELECT, FILE ON *.* TO `u`@`%`']],
        ];
    }

    /** @param list<string> $grants */
    #[DataProvider('rejected')]
    public function test_anything_that_is_not_plain_reading_is_rejected_without_echoing_the_grant(array $grants): void
    {
        try {
            ReadOnlyGrants::assertOnlyReads($grants, 'audit_lab_copy');
            $this->fail('Se esperaba un rechazo.');
        } catch (UnauthorizedAuditEnvironment $e) {
            $this->assertStringNotContainsString('`u`@', $e->getMessage());
        }
    }
}
