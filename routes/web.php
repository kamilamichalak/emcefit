<?php

use App\Http\Controllers\Admin\ClassGroupController;
use App\Http\Controllers\Admin\ClassTypeController;
use App\Http\Controllers\Admin\ClassVariantController;
use App\Http\Controllers\Admin\ClientBookingController;
use App\Http\Controllers\Admin\ClientController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\EnrollmentFollowUpController;
use App\Http\Controllers\Admin\MembershipController;
use App\Http\Controllers\Admin\MembershipTypeController;
use App\Http\Controllers\Admin\PaymentController;
use App\Http\Controllers\Admin\RefundController;
use App\Http\Controllers\Admin\ScheduleController;
use App\Http\Controllers\Client\DashboardController as ClientDashboardController;
use App\Http\Controllers\Client\AnnouncementDismissalController;
use App\Http\Controllers\Client\GiftEntryController;
use App\Http\Controllers\Admin\AnnouncementController;
use App\Http\Controllers\Client\DeductionController;
use App\Http\Controllers\Client\EnrollmentController as ClientEnrollmentController;
use App\Http\Controllers\Client\FreeSpotController as ClientFreeSpotController;
use App\Http\Controllers\Client\MailPreferenceController as ClientMailPreferenceController;
use App\Http\Controllers\Client\MyClassesController as ClientMyClassesController;
use App\Http\Controllers\Client\PaymentInfoController as ClientPaymentInfoController;
use App\Http\Controllers\Client\ReservationController as ClientReservationController;
use App\Http\Controllers\Client\SingleEntryController;
use App\Http\Controllers\ClientActivationController;
use App\Http\Controllers\ClientPasswordResetController;
use App\Http\Controllers\EmailSubmissionController;
use App\Http\Controllers\HelpRequestController;
use App\Http\Controllers\ProfileController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Strona główna eMCeFit (Prompt 20) — publiczny hero; zalogowanych odsyłamy do panelu.
Route::get('/', function (Request $request) {
    if ($request->user()) {
        return redirect()->route('dashboard');
    }

    return Inertia::render('Welcome');
})->name('home');

Route::get('/dashboard', function (Request $request) {
    if ($request->user()?->hasRole('admin')) {
        return redirect()->route('admin.dashboard');
    }

    if ($request->user()?->hasRole('client')) {
        return redirect()->route('client.dashboard');
    }

    return Inertia::render('Dashboard');
})->middleware(['auth', 'verified'])->name('dashboard');

// Aktywacja konta klienta z linku jednorazowego (podpisany URL — patrz kontroler)
Route::get('/activate/{client}', [ClientActivationController::class, 'show'])->name('client.activate.show');
Route::post('/activate/{client}', [ClientActivationController::class, 'store'])->name('client.activate.store');

// Reset hasła klienta z ręcznie wygenerowanego, podpisanego linku (Prompt 18 — bez maili)
Route::get('/reset-hasla/{client}', [ClientPasswordResetController::class, 'show'])->name('client.password-reset.show');
Route::post('/reset-hasla/{client}', [ClientPasswordResetController::class, 'store'])->name('client.password-reset.store');

// Publiczny formularz zbierania e-maili klientek (bez logowania, bez podglądu innych wpisów)
// Instrukcja dla klientek — publiczna
Route::inertia('/jak-to-dziala', 'HowItWorks')->name('how-it-works');

// Pomoc — dostępna także bez logowania
Route::get('/pomoc', [HelpRequestController::class, 'create'])->name('help.create');
Route::post('/pomoc', [HelpRequestController::class, 'store'])->middleware('throttle:5,1')->name('help.store');

// „Dołącz do studia” — samodzielne założenie konta przez nowe klientki (Kamila 23.12.2026).
// Stary formularz /dane (zbieranie maili obecnych klientek) wyłączony — stary link prowadzi na stronę główną.
Route::get('/dolacz', [EmailSubmissionController::class, 'create'])->name('join');
Route::post('/dolacz', [EmailSubmissionController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('join.store');
Route::redirect('/dane', '/', 301);

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::middleware(['auth', 'role:client'])
    ->prefix('panel')
    ->name('client.')
    ->group(function () {
        Route::get('/', [ClientDashboardController::class, 'index'])->name('dashboard');
        Route::post('komunikat/{announcement}/zamknij', [AnnouncementDismissalController::class, 'store'])->middleware('throttle:30,1')->name('announcements.dismiss');
        Route::post('prezent/{offer}', [GiftEntryController::class, 'store'])->middleware('throttle:10,1')->name('gifts.store');
        Route::get('moje-zajecia', [ClientMyClassesController::class, 'index'])->name('classes.index');
        Route::patch('reservations/{reservation}/cancel', [ClientReservationController::class, 'cancel'])->name('reservations.cancel');
        Route::get('wolne-miejsca', [ClientFreeSpotController::class, 'index'])->name('free-spots.index');
        Route::post('wolne-miejsca/{occurrence}', [ClientFreeSpotController::class, 'store'])->middleware('throttle:20,1')->name('free-spots.store');
        Route::get('wejscie-jednorazowe', [SingleEntryController::class, 'index'])->name('single-entry.index');
        Route::post('wejscie-jednorazowe', [SingleEntryController::class, 'store'])->middleware('throttle:10,1')->name('single-entry.store');
        Route::post('odliczenie/{credit}', [DeductionController::class, 'store'])->middleware('throttle:20,1')->name('deductions.store');
        Route::get('enrollment', [ClientEnrollmentController::class, 'create'])->name('enrollment.create');
        Route::post('enrollment', [ClientEnrollmentController::class, 'store'])->name('enrollment.store');
        Route::post('enrollment/otwarty', [ClientEnrollmentController::class, 'storeOpen'])->middleware('throttle:10,1')->name('enrollment.open');
        Route::get('enrollment/{membership}/confirmation', [ClientEnrollmentController::class, 'confirmation'])->name('enrollment.confirmation');
        Route::get('powiadomienia', [ClientMailPreferenceController::class, 'edit'])->name('mail-preferences.edit');
        Route::get('platnosci', [ClientPaymentInfoController::class, 'show'])->name('payment-info');
        Route::patch('powiadomienia', [ClientMailPreferenceController::class, 'update'])->name('mail-preferences.update');
    });

Route::middleware(['auth', 'role:admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
        Route::post('clients/{client}/enrollment/repeat', [EnrollmentFollowUpController::class, 'repeat'])->name('clients.enrollment.repeat');
        Route::post('memberships/{membership}/settle', [EnrollmentFollowUpController::class, 'settle'])->name('memberships.settle');
        Route::post('odliczenia/{credit}/zwrot', [RefundController::class, 'store'])->name('deductions.refund');

        // Komunikaty od studia na stronie Start klientek (spec §27)
        Route::get('komunikaty', [AnnouncementController::class, 'index'])->name('announcements.index');
        Route::post('komunikaty', [AnnouncementController::class, 'store'])->name('announcements.store');
        Route::patch('komunikaty/{announcement}', [AnnouncementController::class, 'update'])->name('announcements.update');
        Route::patch('komunikaty/{announcement}/zakoncz', [AnnouncementController::class, 'end'])->name('announcements.end');

        // Klienci
        Route::get('clients', [ClientController::class, 'index'])->name('clients.index');
        Route::get('clients/create', [ClientController::class, 'create'])->name('clients.create');
        Route::post('clients', [ClientController::class, 'store'])->name('clients.store');
        Route::get('clients/{client}', [ClientController::class, 'show'])->name('clients.show');
        Route::get('clients/{client}/edit', [ClientController::class, 'edit'])->name('clients.edit');
        Route::put('clients/{client}', [ClientController::class, 'update'])->name('clients.update');
        Route::patch('clients/{client}/status', [ClientController::class, 'updateStatus'])->name('clients.status');
        Route::post('clients/{client}/zapis/{occurrence}', [ClientBookingController::class, 'store'])->name('clients.book');
        Route::post('clients/{client}/invitation', [ClientController::class, 'sendInvitation'])->middleware('throttle:10,1')->name('clients.invitation');

        // Karnety klienta
        Route::get('clients/{client}/memberships/create', [MembershipController::class, 'create'])->name('clients.memberships.create');
        Route::post('clients/{client}/memberships', [MembershipController::class, 'store'])->name('clients.memberships.store');
        Route::get('memberships/{membership}/edit', [MembershipController::class, 'edit'])->name('memberships.edit');
        Route::patch('memberships/{membership}', [MembershipController::class, 'update'])->name('memberships.update');
        Route::delete('memberships/{membership}', [MembershipController::class, 'destroy'])->name('memberships.destroy');

        // Zapis klienta na zajęcia w jego imieniu — reużycie flow klienta (Prompt 17)
        Route::get('clients/{client}/enrollment', [ClientEnrollmentController::class, 'create'])->name('clients.enrollment.create');
        Route::post('clients/{client}/enrollment', [ClientEnrollmentController::class, 'store'])->name('clients.enrollment.store');

        // Cennik (typy karnetów) — na tym etapie edytowalna tylko cena
        Route::get('membership-types', [MembershipTypeController::class, 'index'])->name('membership-types.index');
        Route::patch('membership-types/{membershipType}/price', [MembershipTypeController::class, 'updatePrice'])->name('membership-types.price');

        // Płatności
        Route::get('memberships/{membership}/payments/create', [PaymentController::class, 'create'])->name('memberships.payments.create');
        Route::post('memberships/{membership}/payments', [PaymentController::class, 'store'])->name('memberships.payments.store');
        Route::patch('payments/{payment}/status', [PaymentController::class, 'updateStatus'])->name('payments.status');
        Route::patch('payments/{payment}/method', [PaymentController::class, 'updateMethod'])->name('payments.method');

        // Typy zajęć (słownik) — niezależne od grafiku
        Route::get('class-types', [ClassTypeController::class, 'index'])->name('class-types.index');
        Route::post('warianty', [ClassVariantController::class, 'store'])->name('class-variants.store');
        Route::patch('warianty/{variant}', [ClassVariantController::class, 'update'])->name('class-variants.update');
        Route::patch('schedule/warianty', [ClassVariantController::class, 'assignMany'])->name('schedule.variants');
        Route::patch('schedule/occurrences/{occurrence}/wariant', [ClassVariantController::class, 'assign'])->name('schedule.occurrences.variant');
        Route::get('class-types/create', [ClassTypeController::class, 'create'])->name('class-types.create');
        Route::post('class-types', [ClassTypeController::class, 'store'])->name('class-types.store');
        Route::get('class-types/{classType}/edit', [ClassTypeController::class, 'edit'])->name('class-types.edit');
        Route::put('class-types/{classType}', [ClassTypeController::class, 'update'])->name('class-types.update');
        Route::delete('class-types/{classType}', [ClassTypeController::class, 'destroy'])->name('class-types.destroy');

        // Wzorzec tygodniowy grafiku (class_groups)
        Route::get('class-groups', [ClassGroupController::class, 'index'])->name('class-groups.index');
        Route::get('class-groups/create', [ClassGroupController::class, 'create'])->name('class-groups.create');
        Route::post('class-groups', [ClassGroupController::class, 'store'])->name('class-groups.store');
        Route::post('class-groups/copy', [ClassGroupController::class, 'copyPattern'])->name('class-groups.copy');
        Route::get('class-groups/{classGroup}/edit', [ClassGroupController::class, 'edit'])->name('class-groups.edit');
        Route::put('class-groups/{classGroup}', [ClassGroupController::class, 'update'])->name('class-groups.update');
        Route::delete('class-groups/{classGroup}', [ClassGroupController::class, 'destroy'])->name('class-groups.destroy');

        // Harmonogram miesięczny (class_schedule)
        Route::get('schedule', [ScheduleController::class, 'index'])->name('schedule.index');
        Route::post('schedule/generate', [ScheduleController::class, 'generate'])->name('schedule.generate');
        Route::patch('schedule/enrollment', [ScheduleController::class, 'setEnrollmentOpen'])->name('schedule.enrollment');
        Route::post('schedule/enrollment/notify', [ScheduleController::class, 'notifyEnrollment'])->name('schedule.enrollment.notify');
        Route::patch('schedule/occurrences/{occurrence}/cancel', [ScheduleController::class, 'cancelOccurrence'])->name('schedule.occurrences.cancel');
        Route::patch('schedule/occurrences/{occurrence}/restore', [ScheduleController::class, 'restoreOccurrence'])->name('schedule.occurrences.restore');
        Route::patch('schedule/occurrences/{occurrence}/prezenty', [ScheduleController::class, 'setGifts'])->name('schedule.occurrences.gifts');
    });

require __DIR__.'/auth.php';
