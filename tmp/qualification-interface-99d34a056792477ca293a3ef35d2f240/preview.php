<?php
declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

$root = __DIR__;
$source = dirname($root, 2);
if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (is_string($path) && str_starts_with($path, '/build/') && is_file($root.'/public'.$path)) {
        return false;
    }
}
foreach (['http', 'https', 'ftp', 'ftps'] as $protocol) {
    if (in_array($protocol, stream_get_wrappers(), true)) stream_wrapper_unregister($protocol);
}
if (PDO::getAvailableDrivers() !== ['sqlite'] || function_exists('curl_exec') || function_exists('stream_socket_client')) exit(9);
$db = $root.'/fixture.sqlite';
if (PHP_SAPI === 'cli' && ! is_file($db)) touch($db);
foreach ([
    'APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('Q', 32)), 'APP_URL' => 'http://127.0.0.1:48752',
    'APP_DEBUG' => 'true', 'APP_CONFIG_CACHE' => $root.'/unused.php', 'APP_ROUTES_CACHE' => $root.'/unused-routes.php',
    'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db, 'DB_URL' => '', 'BCRYPT_ROUNDS' => '4', 'SESSION_DRIVER' => 'file',
    'CACHE_STORE' => 'array', 'LOG_CHANNEL' => 'single', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync',
    'SUPERPDP_ENVIRONMENT' => 'production', 'SUPERPDP_PRODUCTION_PARTY_READS_ENABLED' => 'false',
    'SUPERPDP_PRODUCTION_SEND_ENABLED' => 'false', 'SUPERPDP_RECEPTION_SCHEDULE_ENABLED' => 'false',
    'STRIPE_KEY' => '', 'STRIPE_SECRET' => '', 'STRIPE_WEBHOOK_SECRET' => '',
] as $key => $value) {
    putenv($key.'='.$value); $_ENV[$key] = $_SERVER[$key] = $value;
}
require $source.'/vendor/autoload.php';
$app = require $source.'/bootstrap/app.php';
$app->useEnvironmentPath($root)->useStoragePath($root.'/storage')->usePublicPath($root.'/public');
$console = $app->make(Kernel::class);
$console->bootstrap();
if (realpath(DB::connection()->getDatabaseName()) !== realpath($db)) exit(10);
Illuminate\Support\Facades\Http::preventStrayRequests();
Saloon\Config::preventStrayRequests();
if (PHP_SAPI === 'cli') {
    $console->call('migrate', ['--force' => true]);
    $owner = User::factory()->create(['name' => 'Artisan de qualification']);
    $other = User::factory()->create(['name' => 'Compte sans document']);
    foreach ([$owner,$other] as $user) $user->company()->create(['company_name' => 'Atelier fictif de qualification', 'siret' => '73282932000074']);
    $client = $owner->clients()->create(['company_name' => 'Client fictif avec une dénomination commerciale longue', 'client_type' => 'professional']);
    $quote = $owner->quotes()->create(['client_id' => $client->id, 'quote_number' => 'DEVIS-DEMO-00001', 'status' => 'brouillon',
        'date' => '2026-11-20', 'total_ttc' => '1250.00', 'subtotal_ht' => '1041.67', 'total_tva' => '208.33']);
    $invoice = $owner->invoices()->create(['client_id' => $client->id, 'document_status' => 'issued', 'invoice_number' => 'FACTURE-DEMO-00001',
        'date' => '2026-11-20', 'due_date' => '2026-12-20', 'status' => 'partiellement_payee', 'total_ttc' => 120,
        'subtotal_ht'=>100, 'total_tva'=>20, 'amount_paid'=>40]);
    $invoice->items()->create(['description' => 'Pose avec diagnostic de l’installation dans un logement ancien', 'quantity' => 1,
        'unit_price_ht' => 100, 'line_total_ht' => 100, 'tva_rate' => 20]);
    $invoice->payments()->create(['paid_at' => '2026-11-22', 'amount' => 40, 'method' => 'Virement']);
    $invoice->creditNotes()->create(['user_id'=>$owner->id,'credit_note_number'=>'AVOIR-DEMO-00001','date'=>'2026-11-25','status'=>'issued',
        'reason'=>'Fixture','subtotal_ht'=>10,'total_tva'=>2,'total_ttc'=>12]);
    $invoice->reportingAssessments()->create(['company_id'=>$owner->company->id,'revision'=>1,
        'period_start'=>'2026-11-01','period_end'=>'2026-11-30','facts'=>['scope'=>'within','buyer_tax_status'=>'taxable',
        'buyer_establishment'=>'abroad','vat_due_on_collection'=>'yes'], 'result'=>['transaction'=>'international_b2b','payment'=>'collection']]);
    $purchase = $owner->company->supplierInvoices()->create(['superpdp_invoice_id'=>123,'direction'=>'in',
        'invoice_number'=>'ACHAT-DEMO-00001','invoice_date'=>'2026-11-20','supplier_name'=>'Fournisseur fictif',
        'total_ht'=>100,'total_vat'=>20,'total_ttc'=>120,'currency'=>'EUR']);
    $purchase->items()->create(['line_number'=>1,'description'=>'Composant','quantity'=>1,'unit_price_ht'=>100,'line_total_ht'=>100,'vat_rate'=>20]);
    $args = [
        'home'=>['home'], 'pricing'=>['pricing'], 'contact'=>['contact'], 'legal'=>['legal.mentions'],
        'register'=>['register'], 'login'=>['login'], 'dashboard'=>['dashboard'], 'clients'=>['clients.index'],
        'quotes'=>['quotes.index'], 'quote_create'=>['quotes.create'], 'quote'=>['quotes.show',$quote], 'invoices'=>['invoices.index'],
        'invoice_create'=>['invoices.create'], 'invoice_payments_credit_notes'=>['invoices.show',$invoice], 'schedule'=>['schedule.index'],
        'purchases'=>['supplier-invoices.index'], 'purchase'=>['supplier-invoices.show',$purchase],
        'electronic_invoicing'=>['electronic-invoicing.index'], 'electronic_preparation'=>['invoices.electronic-preparation',$invoice],
        'reporting'=>['invoices.reporting-assessment',$invoice], 'reporting_payment'=>['invoices.reporting-payment',[$invoice,$invoice->payments()->first()]],
        'reporting_period'=>['electronic-invoicing.reporting.period',['date'=>'2026-11-20','regime'=>'normal_quarterly','flow'=>'payment']],
        'company'=>['company.edit'], 'billing'=>['billing.index'], 'profile'=>['profile.edit'],
    ];
    $paths = [];
    foreach ($args as $name => $route) $paths[$name] = route(...$route);
    file_put_contents($root.'/routes.json', json_encode($paths, JSON_THROW_ON_ERROR));
    return;
}
Route::get('/qualification/login/{id}', function (string $id) {
    abort_unless(in_array($id,['1','2'],true), 404);
    auth()->loginUsingId((int) $id);
    return response('Compte fictif actif.');
})->middleware('web');
$app->handleRequest(Request::capture());
