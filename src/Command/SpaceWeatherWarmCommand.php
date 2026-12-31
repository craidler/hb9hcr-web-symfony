<?php

namespace App\Command;

use App\Service\SpaceWeather;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'spaceweather:warm',
    description: 'Fetches fresh NOAA SWPC space weather data and warms the application cache.',
)]
class SpaceWeatherWarmCommand extends Command
{
    public function __construct(
        private readonly SpaceWeather $spaceWeather,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Warming NOAA SWPC Space Weather Cache');

        $results = $this->spaceWeather->warmCache();
        $failures = 0;

        foreach ($results as $endpoint => $ok) {
            if ($ok) {
                $io->text(sprintf(' <info>✔</info> %s', $endpoint));
            } else {
                $io->text(sprintf(' <error>✘</error> %s (empty or failed)', $endpoint));
                $failures++;
            }
        }

        if ($failures > 0) {
            $io->warning(sprintf('%d endpoint(s) failed to warm. Check var/log/dev.log for details.', $failures));
            return Command::FAILURE;
        }

        $io->success('All space weather endpoints cached successfully for 1 hour.');

        return Command::SUCCESS;
    }
}
