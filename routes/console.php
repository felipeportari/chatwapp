<?php

use Illuminate\Support\Facades\Schedule;

// Reconcile connection status with Evolution's connectionState.
Schedule::command('instances:reconcile')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

// Raw webhook events expire after 14 days.
Schedule::command('webhook-events:prune')->dailyAt('03:15')->onOneServer();
