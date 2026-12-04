<?php

use App\Actions\SetupWizard\ApplySetupWizardAction;
use App\Exceptions\SetupWizard\SetupWizardException;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[$restaurantId, $userId, $planJson] = [(int) $argv[1], (int) $argv[2], $argv[3]];
try {
    $outcome = app(ApplySetupWizardAction::class)->execute(Restaurant::query()->findOrFail($restaurantId), User::query()->findOrFail($userId), json_decode($planJson, true, flags: JSON_THROW_ON_ERROR));
    echo json_encode(['replayed' => $outcome['replayed'], 'status' => $outcome['wizard']->status]);
} catch (SetupWizardException $e) {
    echo json_encode(['code' => $e->errorCode]);
}
