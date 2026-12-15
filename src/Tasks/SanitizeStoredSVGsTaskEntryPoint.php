<?php

namespace Restruct\Silverstripe\SVG\Tasks;

use SilverStripe\Control\Director;
use SilverStripe\Core\Convert;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/*
 * Version-specific entry point for SanitizeStoredSVGsTask.
 *
 * Declared twice, once per Silverstripe major, for the reasons given in
 * ClearSVGVariantsTaskEntryPoint (BuildTask changed shape between 5 and 6 in ways one class body
 * cannot satisfy, and a guarded second task class breaks the task list). PolyOutput exists only
 * on Silverstripe 6, so its presence is the version switch.
 */
if (class_exists(PolyOutput::class)) {
    /**
     * Silverstripe 6: sake command `tasks:SanitizeStoredSVGsTask`, or dev/tasks/SanitizeStoredSVGsTask.
     */
    trait SanitizeStoredSVGsTaskEntryPoint
    {
        /**
         * Static on SS6 (PolyCommand::getDescription()); see ClearSVGVariantsTaskEntryPoint
         */
        public static function getDescription(): string
        {
            return _t(
                static::class . '.description',
                'Runs the SVG sanitizer over SVGs already in the asset store. Dry run unless --confirm.'
            );
        }

        public function getOptions(): array
        {
            return [
                // No --verbose: sake defines it globally (see ClearSVGVariantsTaskEntryPoint)
                new InputOption('confirm', 'c', InputOption::VALUE_NONE, 'Sanitize and write back (without this flag, only lists what would change)'),
                new InputOption('unpublish-refused', null, InputOption::VALUE_NONE, 'With --confirm: unpublish published files the sanitizer refuses (never deletes them)'),
            ];
        }

        /**
         * How to ask for a real run, in this major's syntax (used in the messages)
         */
        protected function confirmHint(): string
        {
            return '--confirm';
        }

        /**
         * How to ask for unpublishing refused files, in this major's syntax
         */
        protected function unpublishHint(): string
        {
            return '--unpublish-refused';
        }

        protected function execute(InputInterface $input, PolyOutput $output): int
        {
            $this->sanitizeStored(
                (bool)$input->getOption('confirm'),
                (bool)$input->getOption('unpublish-refused'),
                $output->isVerbose(),
                function (string $line) use ($output): void {
                    // PolyOutput renders the <info>/<comment> tags for both ANSI and HTML
                    $output->writeln($line);
                }
            );

            return Command::SUCCESS;
        }
    }
} else {
    /**
     * Silverstripe 5: dev/tasks/SanitizeStoredSVGsTask (browser or `sake dev/tasks/...`).
     */
    trait SanitizeStoredSVGsTaskEntryPoint
    {
        /**
         * An instance method on SS5; see ClearSVGVariantsTaskEntryPoint
         *
         * @return string
         */
        public function getDescription()
        {
            return 'Runs the SVG sanitizer over SVGs already in the asset store. Dry run unless confirm=1.';
        }

        /**
         * How to ask for a real run, in this major's syntax (used in the messages)
         */
        protected function confirmHint(): string
        {
            return 'confirm=1';
        }

        /**
         * How to ask for unpublishing refused files, in this major's syntax
         */
        protected function unpublishHint(): string
        {
            return 'unpublish-refused=1';
        }

        /**
         * @param \SilverStripe\Control\HTTPRequest $request
         * @return void
         */
        public function run($request)
        {
            $cli = Director::is_cli();

            $this->sanitizeStored(
                $request->getVar('confirm') === '1',
                $request->getVar('unpublish-refused') === '1',
                $request->getVar('verbose') === '1',
                function (string $line) use ($cli): void {
                    // Lines carry symfony/console style tags (<info>, <comment>) for SS6's
                    // PolyOutput; SS5 has no formatter for them, so strip them and escape.
                    $text = strip_tags($line);
                    echo $cli ? $text . PHP_EOL : '<p>' . Convert::raw2xml($text) . "</p>\n";
                }
            );
        }
    }
}
