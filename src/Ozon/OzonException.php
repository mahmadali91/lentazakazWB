<?php
declare(strict_types=1);

namespace App\Ozon;

/** Ошибка API Ozon: HTTP-статус, задержка перед повтором и понятное объяснение для пользователя. */
final class OzonException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly int $retryAfter = 0,
        public readonly int $grpcCode = 0,
    ) {
        parent::__construct($message, $status);
    }

    public function isRateLimit(): bool
    {
        return $this->status === 429 || $this->grpcCode === 8;
    }

    public function isAuthError(): bool
    {
        return in_array($this->status, [401, 403], true) || $this->grpcCode === 16 || $this->grpcCode === 7;
    }

    /** Сообщение, которое можно показать клиенту. */
    public function humanMessage(): string
    {
        $msg = trim($this->getMessage());
        return match (true) {
            $this->status === 0 => $msg !== '' ? $msg : 'Нет связи с API Ozon',
            $this->status === 401 => 'Ozon отклонил ключ (401). Проверьте Client-Id и Api-Key в кабинете продавца.',
            $this->status === 403 => 'Ключу не хватает прав (403): ' . ($msg !== '' ? $msg : 'добавьте роль в настройках Seller API.'),
            $this->status === 429 => 'Превышен лимит запросов к Ozon (429). Повторим позже.',
            $this->status >= 500 => 'Ozon вернул ошибку ' . $this->status . '. Повторим позже.',
            default => $msg !== '' ? $msg : ('Ошибка API Ozon (' . $this->status . ')'),
        };
    }
}
