<?php

namespace App\Support;

/**
 * Whether this request is the Check-In Desk (or its checked-in roster) in
 * training mode, so that TrainingExampleScope lets its example events,
 * members, visits and subscriptions through. Held in the
 * container per request (a scoped binding, see AppServiceProvider), never
 * a static: every other page, command and request keeps them hidden.
 */
class TrainingMode
{
    public bool $showsExamples = false;
}
