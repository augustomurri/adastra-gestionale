<?php

namespace App\Service\Sdi;

use App\Enum\SdiStatus;

final class SdiUpdate
{
    public function __construct(
        public readonly SdiStatus $status,
        public readonly ?string $message = null,
    ) {
    }
}
