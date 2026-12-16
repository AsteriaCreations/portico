<?php

namespace App\Filament\Admin\Pages;

use App\Enums\DeskUndoKind;
use App\Exceptions\CheckInRefused;
use App\Filament\Concerns\TranslatesPageLabels;
use App\Models\DeskUndo;
use App\Models\Member;
use App\Models\User;
use App\Services\DeskUndoActivity;
use App\Services\DeskUndoService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * The Desk Undo screen: take back a desk refund, a departure, a sale or a
 * whole check-in done by mistake. Door+ sees only the last member they served; Manager+ can pick
 * any member, and so can a Door login whose undo access (User::deskUndoAccess()) gives it
 * that reach -- under "With a Manager's PIN", a Manager approves on the spot. The rules and the writes live in DeskUndoService; this page
 * resolves the member server-side, shows what can be undone, collects the
 * reason, and re-checks the gate.
 */
class UndoAtDesk extends Page
{
    use TranslatesPageLabels;

    protected string $view = 'filament.admin.pages.undo-at-desk';

    protected static ?string $slug = 'desk-undo';

    protected static ?string $title = 'Desk Undo';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnLeft;

    protected static ?string $navigationLabel = 'Desk Undo';

    protected static string|UnitEnum|null $navigationGroup = 'Front of House';

    protected static ?int $navigationSort = 2;

    /**
     * @var array<string, mixed>
     */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Gate::allows('undo-desk-activity');
    }

    public function mount(): void
    {
        $this->form->fill([
            'member_id' => $this->service()->lastMemberFor(auth()->user())?->id,
            'activities' => [],
        ]);
    }

    public function canPickAnyMember(): bool
    {
        return Gate::allows('undo-desk-activity-any-member');
    }

    /**
     * Door: always their own last member, whatever the form says. Manager+:
     * the member they picked.
     */
    public function getMember(): ?Member
    {
        if (! $this->canPickAnyMember()) {
            return $this->service()->lastMemberFor(auth()->user());
        }

        $memberId = $this->data['member_id'] ?? null;

        return $memberId ? Member::find($memberId) : null;
    }

    /**
     * @return Collection<int, DeskUndoActivity>
     */
    public function getActivities(): Collection
    {
        $member = $this->getMember();

        if ($member === null || $this->service()->memberRefusal($member, auth()->user()) !== null) {
            return collect();
        }

        return $this->service()->activitiesFor($member, auth()->user());
    }

    /**
     * Whether what's ticked needs a Manager's desk PIN for this login.
     */
    public function needsApproval(): bool
    {
        $member = $this->getMember();
        $keys = array_values($this->data['activities'] ?? []);

        return $member !== null && $keys !== []
            && $this->service()->needsApproval($member, $keys, auth()->user());
    }

    public function isTrainingMode(): bool
    {
        return (bool) session('checkin.training_mode', false);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Select::make('member_id')
                    ->label(__('Member'))
                    ->visible(fn (): bool => $this->canPickAnyMember())
                    ->live()
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => CheckIn::searchMembers($search)
                        ->mapWithKeys(fn (Member $member): array => [$member->id => Member::pickerLabel($member, $search)])
                        ->all())
                    ->getOptionLabelUsing(fn ($value): ?string => ($member = Member::find($value)) ? Member::pickerLabel($member) : null)
                    ->afterStateUpdated(fn (callable $set) => $set('activities', [])),
                CheckboxList::make('activities')
                    ->label(__('What to undo'))
                    ->options(fn (): array => $this->getActivities()->mapWithKeys(fn (DeskUndoActivity $activity): array => [$activity->key => $activity->label])->all())
                    ->descriptions(fn (): array => $this->getActivities()->mapWithKeys(fn (DeskUndoActivity $activity): array => [$activity->key => $activity->refusal ?? $activity->detail])->all())
                    ->disableOptionWhen(fn (string $value): bool => $this->getActivities()->firstWhere('key', $value)?->refusal !== null)
                    ->visible(fn (): bool => $this->getActivities()->isNotEmpty())
                    // Redraws the Manager PIN fields as things are ticked.
                    ->live()
                    ->required(),
                TextInput::make('reason')
                    ->label(__('Reason'))
                    ->visible(fn (): bool => $this->getActivities()->isNotEmpty())
                    ->required()
                    ->maxLength(200),
                Select::make('approver_id')
                    ->label(__('Approving Manager'))
                    ->options(fn (): array => User::query()->deskApprovers()->orderBy('name')->pluck('name', 'id')->all())
                    ->helperText(fn (): string => User::query()->deskApprovers()->exists()
                        ? __('This member isn\'t the last one you served, or it\'s more than :minutes minutes ago, so a Manager has to approve. Ask one to pick their name and type their desk PIN.', ['minutes' => $this->service()->windowMinutes()])
                        : __('This needs a Manager, and no Manager has set a desk PIN yet (My account).'))
                    ->visible(fn (): bool => $this->needsApproval())
                    ->required(fn (): bool => $this->needsApproval()),
                TextInput::make('approval_pin')
                    ->label(__('Manager PIN'))
                    ->password()
                    ->autocomplete('off')
                    ->extraInputAttributes(['inputmode' => 'numeric'])
                    ->visible(fn (): bool => $this->needsApproval())
                    ->required(fn (): bool => $this->needsApproval()),
            ]);
    }

    public function undoAction(): Action
    {
        return Action::make('undo')
            ->label(__('Undo'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->visible(fn (): bool => $this->getActivities()->contains(fn (DeskUndoActivity $activity): bool => $activity->refusal === null))
            ->requiresConfirmation()
            ->modalHeading(__('Undo the ticked activities?'))
            ->modalDescription(__('Each undo is kept on the member\'s record with your reason, and the Owners are notified.'))
            ->modalSubmitActionLabel(__('Undo'))
            ->action(function (): void {
                $data = $this->form->getState();

                if ($this->isTrainingMode()) {
                    Notification::make()
                        ->title(__('Practice only — nothing saved'))
                        ->body(__('Practice: undo simulated.'))
                        ->warning()
                        ->send();

                    return;
                }

                abort_unless(Gate::allows('undo-desk-activity'), 403);

                $member = $this->getMember();
                abort_unless($member, 404);

                try {
                    $undos = $this->service()->undo(
                        $member,
                        array_values($data['activities'] ?? []),
                        auth()->user(),
                        $data['reason'],
                        $data['approver_id'] ?? null,
                        $data['approval_pin'] ?? null,
                    );
                } catch (CheckInRefused $refused) {
                    // Never left sitting in the form for the next try.
                    $this->data['approval_pin'] = null;

                    Notification::make()
                        ->title($refused->title)
                        ->body($refused->body)
                        ->warning()
                        ->persistent()
                        ->send();

                    return;
                }

                $voided = $undos->contains(fn (DeskUndo $undo): bool => $undo->kind === DeskUndoKind::CheckIn);

                Notification::make()
                    ->title(__('Undone for :name', ['name' => $member->displayName()]))
                    ->body($this->service()->moneyInstruction($undos))
                    ->success()
                    ->persistent()
                    // A voided visit is usually followed by a fresh check-in.
                    ->actions($voided ? [
                        Action::make('backToDesk')
                            ->label(__('Back to the desk'))
                            ->url(CheckIn::getUrl(['member' => $member->id])),
                    ] : [])
                    ->send();

                $this->form->fill([
                    'member_id' => $member->id,
                    'activities' => [],
                    'reason' => null,
                    'approver_id' => null,
                    'approval_pin' => null,
                ]);
            });
    }

    private function service(): DeskUndoService
    {
        return app(DeskUndoService::class);
    }
}
