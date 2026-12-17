<?php

use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class)->in('Feature');

/**
 * Every toast sent so far, read the way Notification::assertNotified() does,
 * for a test that checks a body (assertNotified only matches a title or the
 * whole notification). Since Filament 5.11, send() queues to a mailbox that
 * a request's middleware publishes, and the component's mount() no longer
 * reads it, so flush and pull explicitly.
 *
 * @return Collection<string, Notification>
 */
function sentNotifications(): Collection
{
    app(NotificationMailbox::class)->flush();

    $component = new Notifications;
    $component->mount();
    $component->pullNotificationsFromSession();

    return $component->notifications;
}

/**
 * Fakes mysqldump for backup:database, which runs it with --result-file:
 * writes $sql to that file, as the real one would, and exits with
 * $exitCode (a failed dump may still leave a part-written file).
 *
 * @param  string|list<string>  $sql  the dump, or its lines
 */
function fakeMysqldump(string|array $sql = '-- fake sql dump contents', string $errorOutput = '', int $exitCode = 0): void
{
    Process::fake(['*' => function (PendingProcess $process) use ($sql, $errorOutput, $exitCode) {
        $resultFile = collect((array) $process->command)
            ->first(fn (string $argument): bool => str_starts_with($argument, '--result-file='));

        if ($resultFile !== null) {
            File::put(substr($resultFile, strlen('--result-file=')), is_array($sql) ? implode("\n", $sql)."\n" : $sql);
        }

        return Process::result(errorOutput: $errorOutput, exitCode: $exitCode);
    }]);
}
