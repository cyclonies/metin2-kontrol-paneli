<?php
declare(strict_types=1);

namespace M2\Http;

use RuntimeException;

/** An error whose message is safe to show to the user. */
final class ApiError extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 400,
        public readonly string $errorCode = 'bad_request',
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public static function notFound(string $message = 'Bulunamadı.'): self
    {
        return new self($message, 404, 'not_found');
    }

    public static function forbidden(string $message = 'Bu işlem için yetkiniz yok.'): self
    {
        return new self($message, 403, 'forbidden');
    }

    public static function validation(string $field, string $message): self
    {
        return new self($message, 422, 'validation', ['field' => $field]);
    }
}
