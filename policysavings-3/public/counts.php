<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=3600'); // cache 1h; tune as needed

require __DIR__ . '/../src/PlanCounter.php';

try {
    // --- inputs (from ZIP lookup or query params) ---
    $state  = $_GET['state']  ?? '';
    $county = $_GET['county'] ?? '';

    if ($state === '' || $county === '') {
        http_response_code(400);
        echo json_encode(['error' => 'state and county are required']);
        exit;
    }

    // --- load appointment config (per-agent in production) ---
    $cfgPath = __DIR__ . '/../config/appointments.json';
    $config  = json_decode(file_get_contents($cfgPath), true, 512, JSON_THROW_ON_ERROR);

    // --- run the count ---
    $counter = new PlanCounter(__DIR__ . '/../data/plans.sqlite', $config);
    $result  = $counter->count($state, $county);

    // --- render the disclaimer string (brackets removed) ---
    $disclaimer = sprintf(
        'We do not offer every plan available in your area. Currently we represent %d organizations which offer %d products in your area.',
        $result['organizations'],
        $result['products']
    );

    echo json_encode([
        'ok'          => true,
        'organizations' => $result['organizations'],
        'products'      => $result['products'],
        'disclaimer'    => $disclaimer,
        'debug'         => $result['debug'],
    ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok'    => false,
        'error' => $e->getMessage(),
    ]);
}