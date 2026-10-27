<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use phpseclib3\Common\Functions\Strings;
use phpseclib3\Net\SSH2;

/** SSH2 with live terminal resizing (phpseclib has no public "window-change" request). */
final class PtySsh extends SSH2
{
    public function resize(int $cols, int $rows): void
    {
        $channel = self::CHANNEL_EXEC;
        if (!isset($this->server_channels[$channel]) || !$this->isPTYOpen()) {
            return;
        }
        $this->send_binary_packet(Strings::packSSH2(
            'CNsbN4',
            NET_SSH2_MSG_CHANNEL_REQUEST,
            $this->server_channels[$channel],
            'window-change',
            false,
            $cols,
            $rows,
            0,
            0
        ));
    }
}
