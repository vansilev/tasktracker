<?php

use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\TaskAttachmentController;
use App\Http\Controllers\TelegramAppController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Middleware\EnsureCanViewMeetings;
use App\Models\BillingItem;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

Route::redirect('/', '/login');

Route::post('telegram/webhook', TelegramWebhookController::class)
    // Every request comes from Telegram's own addresses, so this limit is shared by everyone:
    // button presses after the morning reminders must fit into it.
    ->middleware('throttle:300,1')
    ->name('telegram.webhook');

// The window Telegram opens over the chat. The page is empty; its data comes only for
// Telegram's signed initData (TelegramAppController).
Route::get('telegram/app', [TelegramAppController::class, 'page'])->name('telegram.app');
Route::post('telegram/app/context', [TelegramAppController::class, 'context'])->middleware('throttle:60,1')->name('telegram.app.context');
Route::post('telegram/app/submit', [TelegramAppController::class, 'submit'])->middleware('throttle:30,1')->name('telegram.app.submit');

Volt::route('dashboard', 'pages.dashboard')
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::middleware(['auth', 'verified'])->group(function () {
    Volt::route('notifications', 'pages.notifications.index')->name('notifications.index');
    Volt::route('tasks', 'pages.tasks.index')->name('tasks.index');
    Volt::route('tasks/create', 'pages.tasks.create')->name('tasks.create');
    Volt::route('tasks/{task}', 'pages.tasks.show')->name('tasks.show');

    // Task 456: meetings from Fireflies. The tab needs «view_meetings» (admins always have it);
    // each page also checks that the person may see that meeting.
    Route::middleware(EnsureCanViewMeetings::class)->group(function () {
        Volt::route('meetings', 'pages.meetings.index')->name('meetings.index');
        // A deleted meeting still opens (links in tasks point to it), with a «deleted» note.
        Volt::route('meetings/{meeting}', 'pages.meetings.show')->name('meetings.show')->withTrashed();
    });

    Route::middleware('billing')->group(function () {
        Volt::route('billing', 'pages.billing.index')->name('billing.index');
        Route::redirect('billing/create', '/billing')->name('billing.create');
        Route::get('billing/{item}', function (BillingItem $item) {
            return redirect()->route('billing.index', ['item' => $item->id]);
        })->name('billing.show');
    });

    Route::post('tasks/{task}/attachments/inline', [TaskAttachmentController::class, 'storeInline'])
        ->middleware('throttle:30,1')
        ->name('tasks.attachments.inline');
    Route::post('pending-attachments/inline', [TaskAttachmentController::class, 'storePendingInline'])
        ->middleware('throttle:30,1')
        ->name('pending.attachments.inline');
    Route::get('pending-attachments/{pending}/download', [TaskAttachmentController::class, 'downloadPending'])
        ->name('pending.attachments.download');
    Route::get('pending-attachments/{pending}/view', [TaskAttachmentController::class, 'viewPending'])
        ->name('pending.attachments.view');
    Route::get('tasks/attachments/{attachment}/download', [TaskAttachmentController::class, 'download'])
        ->name('tasks.attachments.download');
    Route::get('tasks/attachments/{attachment}/view', [TaskAttachmentController::class, 'view'])
        ->name('tasks.attachments.view');
});

Route::view('profile', 'profile')
    ->middleware(['auth'])
    ->name('profile');

Route::get('locale/{locale}', [LocaleController::class, 'switch'])
    ->name('locale.switch');

Route::middleware('guest')->group(function () {
    Route::get('auth/google/redirect', [GoogleAuthController::class, 'redirect'])
        ->middleware('throttle:10,1')
        ->name('auth.google.redirect');

    Route::get('auth/google/callback', [GoogleAuthController::class, 'callback'])
        ->middleware('throttle:10,1')
        ->name('auth.google.callback');
});

require __DIR__.'/auth.php';
require __DIR__.'/admin.php';
