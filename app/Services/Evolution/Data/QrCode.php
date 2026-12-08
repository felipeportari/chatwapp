<?php

namespace App\Services\Evolution\Data;

final readonly class QrCode
{
    public function __construct(
        public ?string $base64,
        public ?string $code,
        public ?string $pairingCode,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            base64: isset($data['base64']) && is_string($data['base64']) ? $data['base64'] : null,
            code: isset($data['code']) && is_string($data['code']) ? $data['code'] : null,
            pairingCode: isset($data['pairingCode']) && is_string($data['pairingCode']) ? $data['pairingCode'] : null,
        );
    }

    public function isEmpty(): bool
    {
        return $this->base64 === null;
    }
}
