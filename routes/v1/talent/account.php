<?php

use App\Modules\V1\Users\Presentation\Http\Controllers\AccountLifecycleController;
use Illuminate\Support\Facades\Route;

Route::get('deletion-eligibility', [AccountLifecycleController::class, 'eligibility']);
Route::delete('/', [AccountLifecycleController::class, 'destroy']);
