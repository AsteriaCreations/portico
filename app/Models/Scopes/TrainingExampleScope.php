<?php

namespace App\Models\Scopes;

use App\Support\TrainingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Hides training-mode example events (events.is_training_example) from
 * every query: the Events list, reports, payouts, the kiosk, scheduled
 * commands, the Prepay and Comp Lists. Only the Check-In Desk in training
 * mode sees them (TrainingMode), and there its own event picker narrows to
 * them; a past visit's real event still loads.
 */
class TrainingExampleScope implements Scope
{
    /**
     * @param  Builder<Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        if (! app(TrainingMode::class)->showsExampleEvents) {
            $builder->where($model->qualifyColumn('is_training_example'), false);
        }
    }
}
