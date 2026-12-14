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

    /* ---------------- satır bazında düzeltme ---------------- */

    private static function hashOf(string $data, int $line): string
    {
        return Proto::lineHash(explode("\n", $data)[$line - 1]);
    }

    private static function expectStatus(int $code, callable $fn): void
    {
        try {
            $fn();
        } catch (ApiError $e) {
            if ($e->status !== $code) {
                throw new \RuntimeException("Beklenen $code, gelen {$e->status}: {$e->getMessage()}");
            }
            return;
        }
        throw new \RuntimeException("Reddedilmeliydi ($code).");
    }

    public function testColumnPlanSuggestsExtraTrailingTabAndListsSimilarRows(): void
    {
        $proto = self::PROTO . "12\tYay\tWEAPON\t\r\n13\tOk\tWEAPON\t\r\n";
        $plan = Proto::plan($proto, null, 5, 'columns');
        $this->assertSame(3, $plan['cols']);
        $this->assertSame(3, $plan['best']);                 // sondaki boş alan
        $this->assertSame(3, $plan['candidates'][0]['col']);
        $this->assertSame(4, $plan['reference']['line']);    // en yakın sağlam satır (yukarıda)
        $this->assertCount(1, $plan['similar']);
        $this->assertSame(6, $plan['similar'][0]['line']);
        $this->assertSame(3, $plan['similar'][0]['best']);
    }

    public function testColumnPlanLeavesAmbiguousChoiceToUser(): void
    {
        $proto = self::PROTO . "12\tx\ty\tz\r\n";
        $plan = Proto::plan($proto, null, 5, 'columns');
        $this->assertNull($plan['best']);
    }

    public function testEquivalentColumnChoicesAreNotAmbiguous(): void
    {
        // Yan yana iki aynı alandan hangisi silinirse silinsin sonuç aynı satır: öneri verilir.
        $proto = self::PROTO . "12\tWEAPON\tWEAPON\tWEAPON\r\n";
        $this->assertSame(1, Proto::plan($proto, null, 5, 'columns')['best']);
    }

    public function testDropAndInsertColumnTouchOnlyThoseRowsAndKeepCrlf(): void
    {
        $proto = self::PROTO . "12\tYay\tWEAPON\t\r\n13\tOk\r\n";
        $r = Proto::applyOps($proto, 'proto', [
            ['op' => 'drop_col', 'line' => 5, 'hash' => self::hashOf($proto, 5), 'col' => 3],
            ['op' => 'insert_col', 'line' => 6, 'hash' => self::hashOf($proto, 6), 'col' => 2, 'value' => 'ARMOR'],
        ]);
        $this->assertSame(self::PROTO . "12\tYay\tWEAPON\r\n13\tOk\tARMOR\r\n", $r['data']);
        $this->assertSame([], Proto::check($r['data'], null)['issues']);
        $this->assertCount(2, $r['changes']);
        $this->assertSame("12\tYay\tWEAPON\t", $r['changes'][0]['before']);
        $this->assertSame("12\tYay\tWEAPON", $r['changes'][0]['after']);
    }

    public function testDuplicatePlanDeleteAndRenumber(): void
    {
        $proto = self::PROTO . "11\tKopya\tWEAPON\r\n";
        $plan = Proto::plan($proto, null, 5, 'duplicate');
        $this->assertSame([3, 5], array_column($plan['rows'], 'line'));
        $this->assertSame(12, $plan['free_vnum']);

        $del = Proto::applyOps($proto, 'proto', [['op' => 'delete_line', 'line' => 5, 'hash' => self::hashOf($proto, 5)]]);
        $this->assertSame(self::PROTO, $del['data']);

        $ren = Proto::applyOps($proto, 'proto', [['op' => 'set_vnum', 'line' => 5, 'hash' => self::hashOf($proto, 5), 'value' => '12']]);
        $this->assertSame(self::PROTO . "12\tKopya\tWEAPON\r\n", $ren['data']);

        // Kullanılan bir vnum'a (aralık içi dahil) taşımak reddedilir.
        foreach (['10', '25'] as $v) {
            self::expectStatus(409, fn() => Proto::applyOps($proto, 'proto', [['op' => 'set_vnum', 'line' => 5, 'hash' => self::hashOf($proto, 5), 'value' => $v]]));
        }
    }

    public function testFixRejectsStaleHeaderRepeatedAndForeignOps(): void
    {
        $proto = self::PROTO . "11\tKopya\tWEAPON\r\n";
        $h = self::hashOf($proto, 5);
        self::expectStatus(409, fn() => Proto::applyOps($proto, 'proto', [['op' => 'delete_line', 'line' => 5, 'hash' => 'eskikimlik00000']]));
        self::expectStatus(422, fn() => Proto::applyOps($proto, 'proto', [['op' => 'delete_line', 'line' => 1, 'hash' => self::hashOf($proto, 1)]]));
        self::expectStatus(422, fn() => Proto::applyOps($proto, 'proto', [
            ['op' => 'delete_line', 'line' => 5, 'hash' => $h], ['op' => 'set_vnum', 'line' => 5, 'hash' => $h, 'value' => '12'],
        ]));
        self::expectStatus(422, fn() => Proto::applyOps($proto, 'proto', [['op' => 'append_name', 'vnum' => '12', 'value' => 'x']]));
        self::expectStatus(422, fn() => Proto::applyOps($proto, 'proto', [['op' => 'insert_col', 'line' => 5, 'hash' => $h, 'col' => 2, 'value' => "A\tB"]]));
        self::expectStatus(422, fn() => Proto::applyOps($proto, 'proto', [['op' => 'drop_col', 'line' => 5, 'hash' => $h, 'col' => 0]]));
    }

    public function testNamesFileFixes(): void
    {
        $names = "VNUM\tLOCALE_NAME\n10\tKılıç\n20\tKalkan\n999\tyetim\n";
        $plan = Proto::plan(self::PROTO, $names, 4, 'orphan_name');
        $this->assertSame('names', $plan['rows'][0]['file']);
        $this->assertSame('11', $plan['template']['f'][0]);   // 999'dan küçük en yakın tekil vnum

        $del = Proto::applyOps($names, 'names', [['op' => 'delete_line', 'line' => 4, 'hash' => self::hashOf($names, 4)]]);
        $this->assertSame("VNUM\tLOCALE_NAME\n10\tKılıç\n20\tKalkan\n", $del['data']);

        $add = Proto::applyOps($names, 'names', [['op' => 'append_name', 'vnum' => '11', 'value' => 'Kılıç+1']]);
        $this->assertSame("VNUM\tLOCALE_NAME\n10\tKılıç\n11\tKılıç+1\n20\tKalkan\n999\tyetim\n", $add['data']);
        self::expectStatus(409, fn() => Proto::applyOps($names, 'names', [['op' => 'append_name', 'vnum' => '20', 'value' => 'x']]));

        $missing = Proto::plan(self::PROTO, $names, 3, 'missing_name');
        $this->assertSame('Kilic+1', $missing['name']);
    }

    public function testCloneRowAddsOrphanToProtoAfterTemplate(): void
    {
        $r = Proto::applyOps(self::PROTO, 'proto', [['op' => 'clone_row', 'line' => 3, 'hash' => self::hashOf(self::PROTO, 3), 'vnum' => '12', 'value' => 'Yeni']]);
        $this->assertSame("VNUM\tNAME\tTYPE\r\n10\tKilic\tWEAPON\r\n11\tKilic+1\tWEAPON\r\n12\tYeni\tWEAPON\r\n20~29\tKalkan\tARMOR\r\n", $r['data']);
        self::expectStatus(409, fn() => Proto::applyOps(self::PROTO, 'proto', [['op' => 'clone_row', 'line' => 3, 'hash' => self::hashOf(self::PROTO, 3), 'vnum' => '21']]));
    }
}
