<?php

use Illuminate\Support\Facades\Route;

// Nothing public here: the tool is the admin panel plus its webhooks.
Route::redirect('/', '/admin');
