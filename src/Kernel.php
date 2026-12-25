<?php

namespace App;

use App\Storage\Installation;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /** Supply missing keys before Symfony resolves the framework secret. */
    public function __construct(string $environment, bool $debug)
    {
        parent::__construct($environment, $debug);
        Installation::initialize($this->getProjectDir() . '/var/private');
    }

    /**
     * @return list<string> An array of allowed values for APP_ENV
     */
    private function getAllowedEnvs(): array
    {
        return ['prod', 'dev', 'test'];
    }
}
