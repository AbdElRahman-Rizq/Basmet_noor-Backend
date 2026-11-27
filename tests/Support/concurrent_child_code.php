<?php

use App\Models\Child;
use App\Support\ChildCodeGenerator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

require __DIR__.'/../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

try {
    $generated = $app->make(ChildCodeGenerator::class)->generate('Qamar', 'Zaid');

    $child = Child::create([
        'parent_id' => null,
        'child_code' => $generated['child_code'],
        'sequence_number' => $generated['sequence_number'],
        'age' => 7,
        'nationality' => 'Saudi',
        'neighborhood' => 'Riyadh',
        'initial_problem' => 'Concurrency probe',
        'knowledge_source_id' => null,
        'identity_verified' => false,
    ]);

    echo json_encode([
        'id' => $child->id,
        'child_code' => $generated['child_code'],
        'sequence_number' => $generated['sequence_number'],
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage().PHP_EOL);

    exit(1);
}
