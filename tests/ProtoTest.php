<?php
declare(strict_types=1);

namespace Tests;

use M2\Http\ApiError;
use M2\Proto;
use PHPUnit\Framework\TestCase;

final class ProtoTest extends TestCase
{
    private const PROTO = "VNUM\tNAME\tTYPE\r\n10\tKilic\tWEAPON\r\n11\tKilic+1\tWEAPON\r\n20~29\tKalkan\tARMOR\r\n";

    public function testCleanFileHasNoIssues(): void
    {
        $r = Proto::check(self::PROTO, "VNUM\tLOCALE_NAME\n10\tKılıç\n11\tKılıç+1\n20\tKalkan\n");
        $this->assertSame(4 - 1, $r['rows']);
        $this->assertSame(3, $r['columns']);
        $this->assertSame([], $r['issues']);
    }

    public function testDetectsColumnsDuplicatesRangesAndNames(): void
    {
        $proto = self::PROTO . "11\tKopya\tWEAPON\n25\tAralikta\tARMOR\nabc\tBozuk\tX\n12\tEksik\n";
        $r = Proto::check($proto, "VNUM\tLOCALE_NAME\n10\ta\n11\tb\n999\tyetim\n");
        $types = array_column($r['issues'], 'type');
        $this->assertSame(2, $r['counts']['duplicate']);   // 11 tekrar, 25 aralığa düşüyor
        $this->assertSame(1, $r['counts']['vnum']);
        $this->assertSame(1, $r['counts']['columns']);
        $this->assertContains('orphan_name', $types);       // 999
        $this->assertContains('missing_name', $types);      // 12, 25
    }

    public function testSetFieldChangesOnlyThatField(): void
    {
        $out = Proto::setField(self::PROTO, '11', 2, 'WEAPON', 'ARMOR');
        $this->assertSame(str_replace("11\tKilic+1\tWEAPON", "11\tKilic+1\tARMOR", self::PROTO), $out);
    }

    public function testSetFieldRejectsStaleTabAndVnumColumn(): void
    {
        foreach ([[2, 'ESKI', 'X', 409], [2, 'WEAPON', "A\tB", 422], [0, '11', '12', 422], [2, 'WEAPON', ' ', 422]] as [$col, $old, $new, $code]) {
            try {
                Proto::setField(self::PROTO, '11', $col, $old, $new);
                $this->fail("Reddedilmeliydi: $new");
            } catch (ApiError $e) {
                $this->assertSame($code, $e->status);
            }
        }
    }

    public function testFindByVnumAndName(): void
    {
        $this->assertCount(1, Proto::find(self::PROTO, '10')['rows']);
        $this->assertCount(2, Proto::find(self::PROTO, 'kilic')['rows']);
    }
}
