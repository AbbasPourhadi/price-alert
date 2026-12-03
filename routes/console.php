<?php

use Illuminate\Support\Facades\Schedule;


Schedule::command('alerts:watch')->everyFifteenSeconds()->withoutOverlapping()->runInBackground();
Schedule::command('alerts:dispatch')->everyTwentySeconds()->withoutOverlapping()->runInBackground();
Schedule::command('alerts:cleanup-expired')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('alerts:cleanup-outbox')->daily()->timezone('UTC')->withoutOverlapping();
