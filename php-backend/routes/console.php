<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('sync:pending')->hourly();
