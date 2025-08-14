<?php

namespace ImLiam\Stopwatch\Command;

use Symfony\Component\Process\Process;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'stopwatch',
    description: 'Start a stopwatch',
)]
class StopwatchCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption(
                'style',
                's',
                InputArgument::OPTIONAL,
                'Choose the style of stopwatch',
                'none'
            )
            ->addArgument(
                'commands',
                InputArgument::IS_ARRAY,
                'Optional commands to run instead of interactive mode'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $commands = $input->getArgument('commands');
        if (!empty($commands)) {
            $this->runProcessMode($commands, $output);
        } else {
            $this->runInteractiveMode($input, $output);
        }

        return Command::SUCCESS;
    }

    /**
     * Runs the stopwatch in interactive mode.
     */
    private function runInteractiveMode(InputInterface $input, OutputInterface $output): void
    {
        // Only works reliably on Unix-like systems.
        if (DIRECTORY_SEPARATOR !== '\\') {
            // Set terminal to raw mode and non-blocking.
            system('stty -icanon -echo');
            stream_set_blocking(STDIN, false);
        }

        // Register signal handler to restore terminal settings on Ctrl+C.
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGINT, function () {
                system('stty icanon echo');
                exit;
            });
        }

        $running = false;
        $startTime = 0.0;
        $elapsedBeforePause = 0.0;
        $lapTimes = [];

        $clock = require __DIR__ . '/../Clocks/' . $input->getOption('style') . '.php';

        // Define and print static controls once.
        $controls = [
            "Stopwatch Controls:",
            "  S - Start/Resume or Pause",
            "  L - Record Lap",
            "  C - Clear laps and reset stopwatch",
            str_repeat('-', 30),
        ];
        foreach ($controls as $line) {
            $output->writeln($line);
        }
        // Calculate the number of lines used by the controls.
        $controlLines = count($controls);

        // Main interactive loop.
        while (true) {
            // Dispatch any pending signals.
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }

            // Non-blocking read for one character.
            $char = $this->readCharacter();
            if ($char !== false) {
                $char = strtoupper($char);
                switch ($char) {
                    case 'S':
                        if (!$running) {
                            // Start/resume the stopwatch.
                            $startTime = microtime(true) - $elapsedBeforePause;
                            $running = true;
                        } else {
                            // Pause the stopwatch.
                            $elapsedBeforePause = microtime(true) - $startTime;
                            $running = false;
                        }
                        break;
                    case 'L':
                        // Record the current lap.
                        $currentTime = $running ? microtime(true) - $startTime : $elapsedBeforePause;
                        $lapTimes[] = $currentTime;
                        break;
                    case 'C':
                        // Clear laps and reset stopwatch.
                        $running = false;
                        $startTime = 0.0;
                        $elapsedBeforePause = 0.0;
                        $lapTimes = [];
                        break;
                    default:
                        // Ignore other keys.
                        break;
                }
            }

            // Calculate elapsed time.
            $elapsed = $running ? microtime(true) - $startTime : $elapsedBeforePause;

            // Determine which ASCII clock frame to show based on circular proximity.
            $currentSeconds = $elapsed % 60;
            $framesCount   = count($clock);
            $interval      = 60 / $framesCount;
            $closestIndex  = 0;
            $minDiff       = 60.0;
            for ($i = 0; $i < $framesCount; $i++) {
                $target = $i * $interval;
                $diff   = abs($currentSeconds - $target);
                $diff   = min($diff, 60 - $diff); // account for wrap-around
                if ($diff < $minDiff) {
                    $minDiff = $diff;
                    $closestIndex = $i;
                }
            }
            $clockFrame = $clock[$closestIndex];

            // Move the cursor to the line just after the controls and clear dynamic area.
            $output->write("\033[" . ($controlLines + 1) . ";0H\033[J");

            // Write dynamic content: stopwatch time, ASCII clock, and laps.
            $output->writeln("Stopwatch: " . $this->formatTime($elapsed));
            $output->writeln($clockFrame);
            $output->writeln("\nLaps:");
            foreach ($lapTimes as $i => $lap) {
                $output->writeln("  Lap " . ($i + 1) . ": " . $this->formatTime($lap));
            }

            // Brief pause to update the UI.
            usleep(100_000); // 100 milliseconds
        }

        // Note: terminal settings restoration code will normally never be reached.
        if (DIRECTORY_SEPARATOR !== '\\') {
            system('stty icanon echo');
        }
    }

    /**
     * Runs the stopwatch in process mode.
     *
     * @param string[] $commands An array of shell commands.
     */
    private function runProcessMode(array $commands, OutputInterface $output): void
    {
        $lapTimes = [];
        $overallStart = microtime(true);

        foreach ($commands as $i => $cmd) {
            // Record a lap just before running each command.
            $lapTimes[] = microtime(true) - $overallStart;
            $output->writeln("Starting command " . ($i + 1) . ": $cmd");

            $process = Process::fromShellCommandline($cmd);
            // Remove timeout restrictions.
            $process->setTimeout(null);
            $process->run(function (string $type, string $buffer) use ($output) {
                $output->write($buffer);
            });
        }
        // Record the final lap.
        $lapTimes[] = microtime(true) - $overallStart;

        $output->writeln("\nAll commands finished. Lap times:");
        foreach ($lapTimes as $i => $lap) {
            $output->writeln("  Lap " . ($i + 1) . ": " . $this->formatTime($lap));
        }
    }

    /**
     * Format seconds into HH:MM:SS.mmm.
     */
    private function formatTime(float $seconds): string
    {
        $hours   = floor($seconds / 3600);
        $minutes = (int) floor(((int) $seconds % 3600) / 60);
        $secs    = (int) floor((int) $seconds % 60);
        $millis  = floor(($seconds - floor($seconds)) * 1000);
        return sprintf('%02d:%02d:%02d.%03d', $hours, $minutes, $secs, $millis);
    }

    /**
     * Read a single character from STDIN in a non-blocking way.
     */
    private function readCharacter(): string|false
    {
        // Attempt to read one character.
        return stream_get_contents(STDIN, 1);
    }
}
