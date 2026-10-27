<?php
declare(strict_types=1);

namespace Tests;

use M2\Http\ApiError;
use M2\Profile;
use PHPUnit\Framework\TestCase;

final class ProfileTest extends TestCase
{
    public function testNormalizeReturnsDefaults(): void
    {
        $norm = Profile::normalize([]);
        $this->assertSame('/usr/game', $norm['root']);
        $this->assertSame('{root}/main/srv1', $norm['srv']);
        $this->assertSame('{share}/locale/turkey/quest', $norm['quest']);
    }

    public function testTemplateResolutionInGet(): void
    {
        $p = Profile::normalize([
            'root' => '/usr/game',
            'srv' => '{root}/main/srv1',
            'share' => '{root}/main/share',
            'quest' => '{share}/locale/turkey/quest',
        ]);
        $questPath = Profile::get('quest', $p);
        $this->assertSame('/usr/game/main/share/locale/turkey/quest', $questPath);
    }

    public function testRejectsPathTraversalInStrict(): void
    {
        $this->expectException(ApiError::class);
        Profile::normalize(['root' => '/usr/game/../../../etc'], true);
    }

    public function testRejectsSpecialCharacters(): void
    {
        $this->expectException(ApiError::class);
        Profile::normalize(['root' => '/usr/game;rm -rf /'], true);
    }
}
