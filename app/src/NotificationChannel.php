<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

/**
 * Bildirim kanalı arayüzü (Notification Channel Interface).
 *
 * Faz 3 gereksinimi: İleride eklenebilecek harici sağlayıcılar (Telegram, Discord, E-posta vb.)
 * için sözleşmeyi tanımlar. Gerçekte yapılandırılmamış harici sağlayıcılar varmış gibi gösterilmez;
 * yalnızca panel içi olay merkezi aktif kanaldır.
 */
interface NotificationChannel
{
    /** Kanalın benzersiz tanımlayıcısı (ör. 'panel', 'telegram', 'discord', 'email') */
    public function id(): string;

    /** Kullanıcı dostu görünen ad */
    public function title(): string;

    /** Kanalın yapılandırılmış ve gönderime hazır olup olmadığı */
    public function isAvailable(): bool;

    /**
     * Olay bildirimi gönderir.
     *
     * @param array<string, mixed> $event Olay verisi (type, severity, source, message, current_val vb.)
     * @return bool Gönderim başarılı ise true
     */
    public function send(array $event): bool;
}
