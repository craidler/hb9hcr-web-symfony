<?php

namespace App\Dto\Bota;

use Symfony\Component\Serializer\Attribute\SerializedName;

final readonly class Bunker
{
    public function __construct(
        public string $reference,
        public float $lat,
        #[SerializedName('long')]
        public float $lng,
        public string $name,
        public string $type,
    ) {}
}