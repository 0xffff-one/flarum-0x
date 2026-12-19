<?php

namespace Flarum0x\Core;

use Flarum\Database\Console\MigrateCommand;
use Symfony\Component\Console\Input\InputOption;

final class SiteMigrateCommand extends MigrateCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('offline', null, InputOption::VALUE_NONE, 'Confirm all HTTP, queue and scheduled writers are stopped');
        $this->addOption('fresh', null, InputOption::VALUE_NONE, 'Initialize an empty, newly installed core');
    }

    public function upgrade(): void
    {
        if (PHP_SAPI !== 'cli' || !$this->input->getOption('offline')) {
            throw new \RuntimeException('Stop writers and run /start-app.sh site-migrate --offline');
        }

        $runner = new SiteMigrations($this->container->make('db')->connection());
        $runner->migrate($this->input->getOption('fresh'), fn () => parent::upgrade());
    }
}
