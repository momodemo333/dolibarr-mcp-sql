<?php

declare(strict_types=1);

namespace DolibarrMcpSql\Tests;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/src/SqlGateway.php';

class SqlGatewayReadGuardTest extends TestCase
{
    private function guard(string $sql): void
    {
        $class = new \ReflectionClass(\DolibarrMcpSql\SqlGateway::class);
        $method = $class->getMethod('assertLooksLikeARead');
        $method->setAccessible(true);
        $method->invoke($class->newInstanceWithoutConstructor(), $sql);
    }

    /**
     * @dataProvider refused
     */
    public function testUnmodelledStatementsAreRefused(string $sql): void
    {
        $this->expectException(\Exception::class);
        $this->guard($sql);
    }

    public static function refused(): array
    {
        return [
            ['WITH x(a,b) AS (TABLE llx_const) SELECT b FROM x LIMIT 200'],
            ['SELECT rowid FROM llx_societe UNION ALL TABLE llx_user'],
            ['select 1 from llx_societe where exists(table llx_const)'],
            ['WITH x(a) AS (VALUES ROW(1)) SELECT a FROM x'],
            ['DELETE FROM llx_societe'],
        ];
    }

    /**
     * @dataProvider allowed
     */
    public function testOrdinaryReadsPass(string $sql): void
    {
        $this->guard($sql);
        $this->addToAssertionCount(1);
    }

    public static function allowed(): array
    {
        return [
            ['SELECT rowid, nom FROM llx_societe LIMIT 200'],
            ["SELECT rowid FROM llx_societe WHERE nom = 'Table ronde' LIMIT 10"],
            ['SELECT `table` FROM llx_societe /* TABLE */ LIMIT 1'],
            ['SELECT TABLE_NAME FROM x LIMIT 1'],
        ];
    }
}
