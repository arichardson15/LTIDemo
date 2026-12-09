<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('grading:recover --limit=100')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::command('observability:snapshot')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2);
