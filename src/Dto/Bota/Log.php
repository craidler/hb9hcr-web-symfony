<?php

namespace App\Dto\Bota;

final readonly class Log
{
    public function __construct(
        public string $id,
        public string $hunter_call,
        public array $reference,
        public \DateTimeImmutable $time,
        public ?string $band = null,
        public ?array $modes = null,
    ) {}
}