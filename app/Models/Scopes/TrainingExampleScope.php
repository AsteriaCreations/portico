<?php

namespace App\Models\Scopes;

use App\Support\TrainingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Hides training-mode examples -- events, members, their visits and
 * subscriptions (is_training_example on each table) -- from every Eloquent
 * query: lists, reports, payouts, the kiosk, scheduled commands, the
 * Prepay and Comp Lists. Only the Check-In Desk in training mode sees them
 * (TrainingMode), and there its own event picker narrows to the example
 * events; a past visit's real event still loads. Raw DB::table() reads of
 * these tables filter is_training_example themselves.
 */
class TrainingExampleScope implements Scope
{
    /**
     * @param  Builder<Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        if (! app(TrainingMode::class)->showsExamples) {
            $builder->where($model->qualifyColumn('is_training_example'), false);
        }
    }
}
