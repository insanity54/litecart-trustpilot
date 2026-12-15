<?php
// Smoke tests for the Trustpilot job module and homepage box.
//
// Runs against a real MariaDB (see tests/run-tests.sh for orchestration)
// with stubbed LiteCart framework classes and a local TLS stub standing in
// for api.trustpilot.com. Exits non-zero if any check fails.
//
// Env: TP_DB_HOST (default lc-mariadb), TP_DB_NAME, TP_DB_USER, TP_DB_PASS,
//      TP_TEST_DIR (default tests/.tmp)

error_reporting(E_ALL & ~E_DEPRECATED);
define('DB_TABLE_PREFIX', 'lc_');
define('ROOT_DIR', dirname(__DIR__));
define('TMP_DIR', getenv('TP_TEST_DIR') ?: (__DIR__ . '/.tmp'));

class database {
  public static $pdo;
  public static function init($tries = 30) {
    $host = getenv('TP_DB_HOST') ?: 'lc-mariadb';
    $name = getenv('TP_DB_NAME') ?: 'litecart_test';
    $user = getenv('TP_DB_USER') ?: 'root';
    $pass = getenv('TP_DB_PASS') ?: 'root';
    for ($i = 0; $i < $tries; $i++) {
      try {
        self::$pdo = new PDO("mysql:host=$host;dbname=$name;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        return;
      } catch (Exception $e) { sleep(2); }
    }
    throw new Exception('Could not connect to MariaDB');
  }
  public static function query($sql) { return self::$pdo->query($sql); }
  public static function fetch($stmt) { $r = $stmt->fetch(PDO::FETCH_ASSOC); return $r !== false ? $r : null; }
  public static function num_rows($stmt) { return $stmt->rowCount(); }
  public static function input($s) { $q = self::$pdo->quote((string)$s); return substr($q, 1, -1); }
}

class settings {
  public static function get($k) { return $k === 'store_name' ? 'Test Store' : ($k === 'store_email' ? 'store@example.com' : ''); }
}

class language {
  public static $languages = ['en' => ['charset' => 'UTF-8', 'direction' => 'ltr'], 'de' => ['charset' => 'UTF-8', 'direction' => 'ltr']];
  public static $selected = ['code' => 'en', 'charset' => 'UTF-8'];
  public static function translate($code, $default = null, $language_code = null) { return $default; }
}

class functions {
  public static function escape_html($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
}

class ent_email {
  public static $sent = [];
  private $to = []; private $subject = ''; private $bodies = [];
  public function add_recipient($email, $name = null) { $this->to = [$email, $name]; return $this; }
  public function set_subject($s) { $this->subject = $s; return $this; }
  public function add_body($c, $html = false) { $this->bodies[] = [$c, $html]; return $this; }
  public function send() { self::$sent[] = ['to' => $this->to, 'subject' => $this->subject, 'bodies' => $this->bodies]; return true; }
}

class cache {
  public static function token($k, $d = [], $s = 'memory', $ttl = 900) { return 'tok'; }
  public static function capture($t) { ob_start(); return true; }
  public static function end_capture($t) { ob_end_flush(); }
}

class ent_view {
  public $snippets = [];
  public function stitch($view) {
    extract($this->snippets);
    ob_start();
    include ROOT_DIR . '/public_html/includes/templates/default.catalog/views/' . basename($view) . '.inc.php';
    return ob_get_clean();
  }
}

class ent_module {
  public $data;
  public function __construct($id) { $this->data['settings'] = $GLOBALS['TP_SETTINGS']; }
}

$failures = [];
function ok($cond, $label) {
  global $failures;
  if ($cond) { echo "PASS: $label\n"; } else { echo "FAIL: $label\n"; $failures[] = $label; }
}
function q($sql) { return database::query($sql); }
function scalar($sql) { $r = database::fetch(q($sql)); return $r ? array_values($r)[0] : null; }

database::init();

// ----- Schema + seed -------------------------------------------------------
q("drop table if exists lc_orders, lc_order_statuses, lc_trustpilot_requests, lc_trustpilot_reviews");
q("create table lc_order_statuses (id int primary key, state varchar(32))");
q("create table lc_orders (id int primary key, order_status_id int, customer_email varchar(128), customer_firstname varchar(64), customer_lastname varchar(64), language_code varchar(2), reference varchar(128), date_updated datetime)");
q("insert into lc_order_statuses values (7,'completed'),(8,'dispatched'),(10,'delivered')");
q("insert into lc_orders values
  (1,10,'buyer1@example.com','Ann','Adams','en','REF1', date_sub(now(), interval 4 day)),
  (2,10,'buyer2@example.com','Bob','Baker','en','REF2', date_sub(now(), interval 40 day)),
  (3,8,'buyer3@example.com','Cat','Clark','en','REF3', now()),
  (4,10,'','Dan','Doe','de','REF4', now()),
  (5,10,'buyer5@example.com','Eve','Evans','en','REF5', now())");

require ROOT_DIR . '/public_html/includes/modules/jobs/job_trustpilot.inc.php';

function make_job($overrides = []) {
  $job = new job_trustpilot();
  $job->settings = array_merge([
    'status' => '1', 'email_status' => '1',
    'trustpilot_url' => 'https://www.trustpilot.com/review/teststore.example.com',
    'email_delay_days' => '3', 'display_status' => '1',
    'num_reviews' => '8', 'min_stars' => '3',
    'business_unit_id' => '', 'api_key' => '', 'priority' => '0',
  ], $overrides);
  return $job;
}
function run_job($job, $force = false) {
  ob_start(); $job->process($force, 0); $out = ob_get_clean();
  return $out;
}

// ----- E: settings structure ------------------------------------------------
$struct = (new job_trustpilot())->settings();
$by_key = [];
foreach ($struct as $s) $by_key[$s['key']] = $s;
ok(($by_key['min_stars']['default_value'] ?? null) === '3', 'E1 min_stars default is 3');
ok(($by_key['email_delay_days']['default_value'] ?? null) === '3', 'E2 email_delay_days default is 3');
ok(($by_key['num_reviews']['default_value'] ?? null) === '3', 'E3 num_reviews default is 3');
foreach (['status','email_status','trustpilot_url','email_delay_days','display_status','num_reviews','min_stars','business_unit_id','api_key','priority'] as $k) {
  ok(isset($by_key[$k]), "E4 setting key exists: $k");
}

// ----- A: email flow ---------------------------------------------------------
$job = make_job();
run_job($job);
ok((int)scalar("select count(*) from lc_trustpilot_requests where order_id=1") === 1, 'A1 delivered order #1 tracked');
ok((int)scalar("select count(*) from lc_trustpilot_requests where order_id=2") === 0, 'A2 backlog order #2 (40d) NOT tracked');
ok((int)scalar("select count(*) from lc_trustpilot_requests where order_id=3") === 0, 'A3 dispatched order #3 NOT tracked');
ok((int)scalar("select count(*) from lc_trustpilot_requests where order_id=4") === 1, 'A4 delivered order #4 tracked (no email addr)');
ok(count(ent_email::$sent) === 0, 'A5 no emails sent before delay elapsed');

q("update lc_trustpilot_requests set date_delivered = date_sub(now(), interval 4 day) where order_id in (1,4)");
q("update lc_orders set order_status_id = 8 where id = 5"); // un-deliver #5
run_job($job);
ok((int)scalar("select count(*) from lc_trustpilot_requests where order_id=5") === 0, 'A6 un-delivered order #5 pruned');
ok(count(ent_email::$sent) === 1, 'A7 exactly one email sent');
if (count(ent_email::$sent) === 1) {
  $mail = ent_email::$sent[0];
  ok($mail['to'][0] === 'buyer1@example.com', 'A8 email addressed to buyer1');
  ok(str_contains($mail['subject'], 'Test Store'), 'A9 subject contains store name');
  ok(str_contains($mail['bodies'][0][0], 'https://www.trustpilot.com/review/teststore.example.com'), 'A10 text body contains Trustpilot URL');
  ok(str_contains($mail['bodies'][0][0], 'order #1'), 'A11 text body references order #1');
  ok($mail['bodies'][1][1] === true && str_contains($mail['bodies'][1][0], 'Review us on Trustpilot'), 'A12 HTML body contains review button');
  ok(str_contains($mail['bodies'][1][0], 'href="https://www.trustpilot.com/review/teststore.example.com"'), 'A13 HTML button links to Trustpilot URL');
}
ok(!empty(scalar("select date_sent from lc_trustpilot_requests where order_id=1")), 'A14 order #1 marked sent');
ok(empty(scalar("select date_sent from lc_trustpilot_requests where order_id=4")), 'A15 order #4 (no email addr) still unsent');
$n = count(ent_email::$sent);
run_job($job);
ok(count(ent_email::$sent) === $n, 'A16 no duplicate email on subsequent run');

// invalid URL guard
ent_email::$sent = [];
$job_bad = make_job(['trustpilot_url' => 'not-a-url']);
$out = run_job($job_bad);
ok(str_contains($out, 'invalid'), 'A17 invalid Trustpilot URL skips sending with warning');

// ----- B: review sync ---------------------------------------------------------
$rev = fn($id, $stars, $title, $text, $name) => ['id' => $id, 'stars' => $stars, 'title' => $title, 'text' => $text, 'consumer' => ['displayName' => $name], 'consumerCountry' => 'GB', 'createdAt' => '2026-01-02T10:00:00.000Z'];
$next = 'https://api.trustpilot.com/v1/private/business-units/BU123/reviews?apikey=TESTKEY&perPage=100&page=2';
file_put_contents(TMP_DIR . '/fixture.json', json_encode([
  'page1' => ['reviews' => [$rev('r1', 5, 'Five Title', 'Great service 😀', 'Alice'), $rev('r2', 2, 'Two Title', 'Meh', 'Bob')], 'links' => ['next' => ['href' => $next]]],
  'page2' => ['reviews' => [$rev('r3', 4, 'Four Title', 'Good', 'Carol')]],
]));
@unlink(TMP_DIR . '/stub.log');

$job_sync = make_job(['email_status' => '0', 'business_unit_id' => 'BU123', 'api_key' => 'TESTKEY']);
run_job($job_sync);
ok((int)scalar("select count(*) from lc_trustpilot_reviews") === 3, 'B1 three reviews synced across 2 pages');
ok((int)scalar("select stars from lc_trustpilot_reviews where review_id='r1'") === 5, 'B2 r1 stars stored');
ok(scalar("select `text` from lc_trustpilot_reviews where review_id='r1'") === 'Great service 😀', 'B3 emoji text stored intact (utf8mb4)');
$log = @file_get_contents(TMP_DIR . '/stub.log') ?: '';
ok(substr_count($log, 'GET ') === 2, 'B4 two API requests made (pagination followed)');
ok(str_contains($log, 'apikey=TESTKEY'), 'B5 api key sent');

run_job($job_sync); // throttled (< 1h since sync)
$log2 = @file_get_contents(TMP_DIR . '/stub.log') ?: '';
ok(substr_count($log2, 'GET ') === 2, 'B6 second run throttled (no extra API call)');

// fixture change: only r1 remains, now 4 stars -> upsert + prune others
file_put_contents(TMP_DIR . '/fixture.json', json_encode([
  'page1' => ['reviews' => [$rev('r1', 4, 'Updated Title', 'Changed', 'Alice')]],
  'page2' => ['reviews' => []],
]));
run_job($job_sync, true); // forced
ok((int)scalar("select count(*) from lc_trustpilot_reviews") === 1, 'B7 stale reviews pruned after forced sync');
ok((int)scalar("select stars from lc_trustpilot_reviews where review_id='r1'") === 4, 'B8 existing review updated (upsert)');
ok(scalar("select title from lc_trustpilot_reviews where review_id='r1'") === 'Updated Title', 'B9 title updated');

// API failure: data kept, no prune
file_put_contents(TMP_DIR . '/fixture.json', json_encode(['__fail500' => true]));
run_job($job_sync, true);
ok((int)scalar("select count(*) from lc_trustpilot_reviews") === 1, 'B10 API failure keeps previously synced reviews');

// ----- D1: install hook recreates tables --------------------------------------
q("drop table lc_trustpilot_reviews, lc_trustpilot_requests");
$job_sync->install();
ok(database::num_rows(q("show tables like 'lc_trustpilot_reviews'")) === 1, 'D1 install() recreates reviews table');
ok(database::num_rows(q("show tables like 'lc_trustpilot_requests'")) === 1, 'D2 install() recreates requests table');

// ----- C: homepage box ----------------------------------------------------------
q("insert into lc_trustpilot_reviews (review_id, stars, title, `text`, consumer_name, consumer_country, date_created, date_synced) values
  ('s5',5,'Five Star Title','Loved it','Fiona','GB', now(), now()),
  ('s4',4,'Four Star Title','Pretty good','Greg','GB', now(), now()),
  ('s3',3,'Three Star Title','Okay','Hana','GB', now(), now()),
  ('s1',1,'One Star Title','Awful','Ivan','GB', now(), now()),
  ('sx',5,'<script>alert(1)</script>','xss test','Mallory','GB', now(), now())");

function run_box() {
  ob_start();
  (function() { include ROOT_DIR . '/public_html/includes/boxes/box_trustpilot_reviews.inc.php'; })();
  return ob_get_clean();
}

$GLOBALS['TP_SETTINGS'] = ['status' => '1', 'display_status' => '1', 'min_stars' => '3', 'num_reviews' => '10', 'trustpilot_url' => 'https://www.trustpilot.com/review/teststore.example.com'];
$out = run_box();
ok(str_contains($out, 'Five Star Title') && str_contains($out, 'Four Star Title') && str_contains($out, 'Three Star Title'), 'C1 reviews >= 3 stars shown');
ok(!str_contains($out, 'One Star Title'), 'C2 review below threshold hidden');
ok(str_contains($out, 'Customer Reviews'), 'C3 box heading present');
ok(substr_count($out, ' filled') === 5 + 4 + 3 + 5, 'C4 filled star count = 5+4+3+5(sx) = 17');
ok(str_contains($out, '&lt;script&gt;') && !str_contains($out, '<script>alert(1)</script>'), 'C5 review title HTML-escaped (XSS safe)');
ok(str_contains($out, 'href="https://www.trustpilot.com/review/teststore.example.com"'), 'C6 Trustpilot footer link present');

$GLOBALS['TP_SETTINGS']['min_stars'] = '5';
$out = run_box();
ok(str_contains($out, 'Five Star Title') && !str_contains($out, 'Three Star Title'), 'C7 min_stars=5 shows only 5-star reviews');

$GLOBALS['TP_SETTINGS']['min_stars'] = '3';
$GLOBALS['TP_SETTINGS']['display_status'] = '0';
ok(run_box() === '', 'C8 box hidden when display_status off');

$GLOBALS['TP_SETTINGS']['display_status'] = '1';
$GLOBALS['TP_SETTINGS']['status'] = '0';
ok(run_box() === '', 'C9 box hidden when module status off');

$GLOBALS['TP_SETTINGS']['status'] = '1';
q("drop table lc_trustpilot_reviews");
ok(run_box() === '', 'C10 box bails silently when reviews table missing');

// ----- D2: uninstall hook -------------------------------------------------------
$job_sync->uninstall();
ok(database::num_rows(q("show tables like 'lc_trustpilot_requests'")) === 0, 'D3 uninstall() drops requests table');
ok(database::num_rows(q("show tables like 'lc_trustpilot_reviews'")) === 0, 'D4 uninstall() drops reviews table');

echo "\n" . ($failures ? count($failures) . " FAILURE(S):\n - " . implode("\n - ", $failures) . "\n" : "ALL TESTS PASSED\n");
exit($failures ? 1 : 0);
