<?php

use App\Modules\V1\Search\Presentation\Http\Controllers\TalentPortalSearchController;
use Illuminate\Support\Facades\Route;

Route::get('/', TalentPortalSearchController::class);
