<?php

use App\Modules\V1\Search\Presentation\Http\Controllers\ClientPortalSearchController;
use Illuminate\Support\Facades\Route;

Route::get('{workspace}/search', ClientPortalSearchController::class);
