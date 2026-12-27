<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function boot(): void
    {
        // Date dei documenti e scadenze seguono sempre l'ora italiana, anche da riga di comando
        date_default_timezone_set('Europe/Rome');
        parent::boot();
    }
}
