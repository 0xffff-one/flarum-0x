<?php

namespace Flarum0x\Core;

use Flarum\Database\Console\MigrateCommand;
use Flarum\Foundation\AbstractServiceProvider;
use FoF\FirstPostApproval\Listeners\CountPostApprovals as Upstream;

final class SiteServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->bind(Upstream::class, CountPostApprovals::class);
        $this->container->bind(MigrateCommand::class, SiteMigrateCommand::class);
        $this->container->booted(function () {
            if (!$this->container->make(Upstream::class) instanceof CountPostApprovals
                || !$this->container->make(MigrateCommand::class) instanceof SiteMigrateCommand) {
                throw new \RuntimeException('Site migration or approval binding missing');
            }
        });
    }
}
