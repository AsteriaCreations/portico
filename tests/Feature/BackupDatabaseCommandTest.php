<?php

use App\Console\Commands\ResetOperationalData;
use App\Enums\Role;
use App\Filament\Admin\Pages\Technical;
use App\Models\CommandRun;
use App\Models\Member;
use App\Models\User;
use App\Services\EmergencyRosterExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->backupDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'portico-backup-test-'.uniqid();
    config([
        'backup.destination' => $this->backupDir,
        'backup.retention_days' => 30,
        'backup.mysqldump_path' => 'mysqldump',
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->backupDir);
});

test('it dumps, compresses, and writes a daily backup', function () {
    fakeMysqldump();

    $this->artisan('backup:database')->assertSuccessful();

    $expectedPath = $this->backupDir.'/daily/portico-'.now()->toDateString().'.sql.gz';
    expect(File::exists($expectedPath))->toBeTrue();
    expect(trim(gzdecode(File::get($expectedPath))))->toBe('-- fake sql dump contents');
});

test('the backup filename prefix is configurable', function () {
    config(['backup.prefix' => 'acme']);
    fakeMysqldump();

    $this->artisan('backup:database')->assertSuccessful();

    $expectedPath = $this->backupDir.'/daily/acme-'.now()->toDateString().'.sql.gz';
    expect(File::exists($expectedPath))->toBeTrue();
});

test('a successful run records a CommandRun success', function () {
    fakeMysqldump();

    $this->artisan('backup:database')->assertSuccessful();

    $run = CommandRun::firstWhere('command', 'backup:database');
    expect($run)->not->toBeNull()
        ->and($run->last_success_at)->not->toBeNull()
        ->and($run->last_success_at->diffInSeconds(now()))->toBeLessThan(5);
});

test('it also writes a monthly copy on the last day of the month', function () {
    fakeMysqldump();

    $lastDayOfMonth = now()->endOfMonth();
    $this->travelTo($lastDayOfMonth);

    $this->artisan('backup:database')->assertSuccessful();

    $expectedPath = $this->backupDir.'/monthly/portico-'.$lastDayOfMonth->format('Y-m').'-monthly.sql.gz';
    expect(File::exists($expectedPath))->toBeTrue();
});

test('it does not write a monthly copy on an ordinary day', function () {
    fakeMysqldump();

    $this->travelTo(now()->startOfMonth());

    $this->artisan('backup:database')->assertSuccessful();

    expect(File::isDirectory($this->backupDir.'/monthly'))->toBeTrue();
    expect(File::files($this->backupDir.'/monthly'))->toBeEmpty();
});

test('it prunes daily backups older than the retention window but keeps recent ones', function () {
    fakeMysqldump();

    File::ensureDirectoryExists($this->backupDir.'/daily');
    $oldFile = $this->backupDir.'/daily/portico-old.sql.gz';
    $recentFile = $this->backupDir.'/daily/portico-recent.sql.gz';
    File::put($oldFile, 'old');
    File::put($recentFile, 'recent');
    touch($oldFile, now()->subDays(45)->timestamp);
    touch($recentFile, now()->subDays(5)->timestamp);

    $this->artisan('backup:database')->assertSuccessful();

    expect(File::exists($oldFile))->toBeFalse();
    expect(File::exists($recentFile))->toBeTrue();
});

test('a dump bigger than one compression piece is written whole, with no temporary files left behind', function () {
    $lines = collect(range(1, 40000))->map(fn (int $i): string => "INSERT INTO members VALUES ({$i}, 'member-{$i}');")->all();
    fakeMysqldump($lines);

    $this->artisan('backup:database')->assertSuccessful();

    $path = $this->backupDir.'/daily/portico-'.now()->toDateString().'.sql.gz';
    expect(explode("\n", trim(gzdecode(File::get($path)))))->toBe($lines)
        ->and(File::exists($path.'.partial'))->toBeFalse()
        ->and(File::exists($path.'.partial.sql'))->toBeFalse();
});

test('a failed dump leaves an earlier backup from today untouched', function () {
    $path = $this->backupDir.'/daily/portico-'.now()->toDateString().'.sql.gz';
    File::ensureDirectoryExists(dirname($path));
    File::put($path, gzencode('-- this morning\'s good backup'));
    fakeMysqldump('-- half a dump', 'lost connection', 2);

    $this->artisan('backup:database')->assertFailed();

    expect(gzdecode(File::get($path)))->toBe('-- this morning\'s good backup')
        ->and(File::exists($path.'.partial'))->toBeFalse()
        ->and(File::exists($path.'.partial.sql'))->toBeFalse();
});

test('it fails cleanly and writes nothing if mysqldump fails', function () {
    Process::fake(['*' => Process::result(output: '', errorOutput: 'access denied', exitCode: 1)]);

    $this->artisan('backup:database')->assertFailed();

    expect(File::files($this->backupDir.'/daily'))->toBeEmpty();

    $run = CommandRun::firstWhere('command', 'backup:database');
    expect($run)->not->toBeNull()
        ->and($run->last_failure_at)->not->toBeNull()
        ->and($run->last_failure_message)->toContain('access denied');
});

test('a backup folder that cannot be created fails with the folder and account named, instead of crashing', function () {
    // A file where the folder should be: mkdir() fails, as it does when the
    // web server's account can't write into another account's OneDrive.
    File::put($this->backupDir, 'not a folder');
    fakeMysqldump();

    $this->artisan('backup:database')
        ->expectsOutputToContain("Can't create the backup folder")
        ->assertFailed();

    $run = CommandRun::firstWhere('command', 'backup:database');
    expect($run->last_failure_message)->toContain("Can't create the backup folder")
        ->and($run->last_failure_message)->toContain('daily');

    File::delete($this->backupDir);
});

test('the technical page reports an unwritable backup folder as a failed backup, not a page error', function () {
    File::put($this->backupDir, 'not a folder');
    fakeMysqldump();
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Owner]));

    Livewire::test(Technical::class)
        ->callAction('runBackupDatabase')
        ->assertNotified('Backup failed');

    File::delete($this->backupDir);
});

test('the reset button stops cleanly when the backup folder cannot be created, deleting nothing', function () {
    File::put($this->backupDir, 'not a folder');
    fakeMysqldump();
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Owner]));
    $member = Member::factory()->create();

    Livewire::test(Technical::class)
        ->callAction('resetOperationalData', data: ['confirmation' => ResetOperationalData::CONFIRMATION_PHRASE])
        ->assertNotified('Reset failed — nothing was deleted');

    expect(Member::whereKey($member->id)->exists())->toBeTrue();

    File::delete($this->backupDir);
});

test('the backup counts as a success before the emergency roster runs, and the roster gets room to run', function () {
    fakeMysqldump();
    config(['backup.emergency_roster' => true]);
    $limitBefore = ini_get('memory_limit');
    ini_set('memory_limit', '128M');

    $seen = [];
    app()->instance(EmergencyRosterExporter::class, new class($seen) extends EmergencyRosterExporter
    {
        public function __construct(private array &$seen) {}

        public function write(?string $path = null): int
        {
            // A fatal out-of-memory here can't be caught: by now the backup
            // must already be recorded as fine.
            $this->seen = [
                'recorded' => CommandRun::firstWhere('command', 'backup:database')?->last_success_at !== null,
                'limit' => ini_get('memory_limit'),
            ];

            return 0;
        }
    });

    try {
        $this->artisan('backup:database')->assertSuccessful();
    } finally {
        ini_set('memory_limit', $limitBefore);
    }

    expect($seen)->toBe(['recorded' => true, 'limit' => '512M']);
});
