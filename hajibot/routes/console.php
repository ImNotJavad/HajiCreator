<?php

use Illuminate\Support\Facades\Schedule;

// Bot timers (scheduled_deletions, expire-locks, daily-stats) now run natively inside the Rust HajiEngine Tokio scheduler.
Schedule::command('hajibot:backup')->dailyAt('03:30')->timezone('Asia/Tehran')->withoutOverlapping();
