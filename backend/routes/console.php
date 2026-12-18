<?php

use Illuminate\Support\Facades\Schedule;

// Auto-close expired etera chereta proformas every minute
Schedule::command('proformas:close-expired')->everyMinute();
