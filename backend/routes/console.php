<?php

use Illuminate\Support\Facades\Schedule;

// Auto-close expired etera chereta proformas every minute
Schedule::command('proformas:close-expired')->everyMinute();

// Generate billing statements for the previous period (idempotent — skips
// owners that already have a statement for the period)
Schedule::command('billing:generate monthly')->daily()->withoutOverlapping();
Schedule::command('billing:generate weekly')->daily()->withoutOverlapping();
