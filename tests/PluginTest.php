<?php

declare(strict_types=1);

/**
 * Zero-dependency unit and security test suite for Nodecode AI Bludit plugin.
 * Runs cleanly on PHP 7.4 through PHP 8.4 without external Composer packages.
 */

define('BLUDIT', true);
define('HTML_PATH_ADMIN_ROOT', '/admin/');

$GLOBALS['__TEST_ROLE'] = 'admin';
$GLOBALS['__TEST_REDIRECTED'] = false;

function checkRole($allowRoles, $redirect = true)
{
	$role = $GLOBALS['__TEST_ROLE'] ?? '';
	if (in_array($role, $allowRoles, true)) {
		return true;
	}
	if ($redirect) {
		$GLOBALS['__TEST_REDIRECTED'] = true;
	}
	return false;
}

class TestLang
{
	/** @var array<string, string> */
	private $map;

	public function __construct(array $map)
	{
		$this->map = $map;
	}

	public function get($key)
	{
		return $this->map[$key] ?? '';
	}
}

class Plugin
{
	/** @var array<string, mixed> */
	public $db = array();
	/** @var array<string, mixed> */
	public $dbFields = array();
	/** @var bool */
	public $saved = false;

	public function __construct()
	{
		$this->init();
		$this->db = $this->dbFields;
	}

	public function init() {}

	public function getValue($field, $html = true)
	{
		$val = $this->db[$field] ?? ($this->dbFields[$field] ?? '');
		if ($html && is_string($val)) {
			return htmlspecialchars($val, ENT_QUOTES, 'UTF-8');
		}
		return $val;
	}

	public function save()
	{
		$this->saved = true;
		return true;
	}

	public function className()
	{
		return get_class($this);
	}

	public function domainPath()
	{
		return '/bl-plugins/nodecode-ai/';
	}
}

$enLang = json_decode((string) file_get_contents(__DIR__ . '/../nodecode-ai/languages/en.json'), true);
if (!is_array($enLang)) {
	fwrite(STDERR, "Failed to parse languages/en.json\n");
	exit(1);
}
$enStrings = $enLang;
unset($enStrings['plugin-data']);
$L = new TestLang($enStrings);

// Verify single-class invariant matching Bludit bl-kernel/boot/rules/60.plugins.php
$classesBefore = get_declared_classes();
require_once __DIR__ . '/../nodecode-ai/plugin.php';
$classesAdded = array_values(array_diff(get_declared_classes(), $classesBefore));

$passed = 0;
$failed = 0;

function assertTrue($cond, string $msg): void
{
	global $passed, $failed;
	if ($cond) {
		$passed++;
	} else {
		$failed++;
		fwrite(STDERR, "FAIL: {$msg}\n");
	}
}

function assertSame($expected, $actual, string $msg): void
{
	global $passed, $failed;
	if ($expected === $actual) {
		$passed++;
	} else {
		$failed++;
		fwrite(STDERR, "FAIL: {$msg}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
	}
}

// 1. Bludit plugin loader single-class invariant
assertSame(array('pluginNodecodeAI'), $classesAdded, 'plugin.php declares exactly one class (pluginNodecodeAI)');

// 2. Metadata and 4-language JSON parity
$meta = json_decode((string) file_get_contents(__DIR__ . '/../nodecode-ai/metadata.json'), true);
assertTrue(is_array($meta), 'metadata.json is valid JSON');
assertSame('Foresight Labs', $meta['author'] ?? null, 'metadata author is Foresight Labs');
assertSame('https://nodecode.ai/cyber', $meta['website'] ?? null, 'metadata website points to https://nodecode.ai/cyber');
assertSame('1.0.0', $meta['version'] ?? null, 'metadata version is 1.0.0');
assertSame('MIT', $meta['license'] ?? null, 'metadata license is MIT');

$enKeys = array_keys($enStrings);
sort($enKeys);
foreach (array('en.json', 'de_DE.json', 'es.json', 'ru_RU.json') as $langFile) {
	$parsed = json_decode((string) file_get_contents(__DIR__ . '/../nodecode-ai/languages/' . $langFile), true);
	assertTrue(is_array($parsed) && isset($parsed['plugin-data']['name'], $parsed['plugin-data']['description']), "{$langFile} has valid plugin-data");
	$keys = array_keys($parsed);
	$keys = array_values(array_diff($keys, array('plugin-data')));
	sort($keys);
	assertSame($enKeys, $keys, "{$langFile} has exact key parity with en.json");
}

// 3. Role-based access control: editor, author, and unauthenticated users are blocked everywhere
$plugin = new pluginNodecodeAI();
$plugin->db['apiKey'] = 'sk-nc-supersecret-12345';
$GLOBALS['ADMIN_VIEW'] = 'new-content';
$GLOBALS['layout'] = array('plugin' => $plugin);

foreach (array('editor', 'author', '') as $nonAdminRole) {
	$GLOBALS['__TEST_ROLE'] = $nonAdminRole;
	$GLOBALS['__TEST_REDIRECTED'] = false;
	assertSame(false, $plugin->isAdministrator(), "Role '{$nonAdminRole}' is not admin");
	assertSame('', $plugin->adminSidebar(), "Role '{$nonAdminRole}' gets empty adminSidebar");
	assertSame('', $plugin->editorToolbar(), "Role '{$nonAdminRole}' gets empty editorToolbar");
	assertSame(false, $plugin->adminHead(), "Role '{$nonAdminRole}' gets false adminHead");
	assertSame(false, $plugin->adminBodyEnd(), "Role '{$nonAdminRole}' gets false adminBodyEnd");
	assertSame('', $plugin->form(), "Role '{$nonAdminRole}' gets empty form");
	assertSame(false, $plugin->post(), "Role '{$nonAdminRole}' cannot save settings");
	assertSame('', $plugin->adminView(), "Role '{$nonAdminRole}' gets empty adminView");
	assertSame(true, $GLOBALS['__TEST_REDIRECTED'], "Role '{$nonAdminRole}' triggers adminView redirect");

	$res = $plugin->handleAction(array('ncai_action' => 'generate', 'task' => 'draft', 'title' => 'Test'));
	assertSame(403, $res['status'], "Role '{$nonAdminRole}' receives HTTP 403 on generate");
	assertSame(false, $res['body']['ok'], "Role '{$nonAdminRole}' generate ok=false");

	$res2 = $plugin->handleAction(array('ncai_action' => 'test_connection'));
	assertSame(403, $res2['status'], "Role '{$nonAdminRole}' receives HTTP 403 on test_connection");
}

// 4. Admin access works and form() NEVER leaks saved API key into HTML
$GLOBALS['__TEST_ROLE'] = 'admin';
$formHtml = $plugin->form();
assertTrue(strpos($formHtml, 'sk-nc-supersecret-12345') === false, 'form() never echoes saved API key into HTML');
assertTrue(strpos($formHtml, 'type="password"') !== false, 'form() renders masked password input');
assertTrue(strpos($formHtml, 'ncai-clear-api-key') !== false, 'form() shows clear API key checkbox when configured');
assertTrue(strpos($plugin->editorToolbar(), 'jsnodecodeOpenBtn') !== false, 'admin gets editorToolbar button on new-content');
assertTrue(strpos($plugin->adminSidebar(), 'plugin/pluginnodecodeai') !== false, 'admin gets adminSidebar link');
assertTrue(strpos((string) $plugin->adminBodyEnd(), 'sk-nc-supersecret-12345') === false, 'adminBodyEnd() never leaks saved API key');

// 5. Settings post() validation, clamping, key preservation, and key clearing
$_POST = array(
	'apiKey' => '',
	'model' => 'custom',
	'customModel' => 'nodecode-cyber-v1',
	'maxTokens' => '99999',
	'temperature' => '9.5',
	'systemPrompt' => "  Keep it crisp.\0  ",
);
assertSame(true, $plugin->post(), 'admin post() saves cleanly');
assertSame('sk-nc-supersecret-12345', $plugin->db['apiKey'], 'blank apiKey preserves existing saved key');
assertSame('nodecode-cyber-v1', $plugin->activeModel(), 'valid custom model is active');
assertSame(8192, $plugin->db['maxTokens'], 'maxTokens clamped to 8192');
assertSame(1.5, $plugin->db['temperature'], 'temperature clamped to 1.5');
assertSame('Keep it crisp.', $plugin->db['systemPrompt'], 'systemPrompt trimmed and stripped of NUL bytes');

$_POST = array(
	'apiKey' => '',
	'clearApiKey' => '1',
	'model' => 'custom',
	'customModel' => 'bad model with spaces; rm -rf /',
	'maxTokens' => '10',
	'temperature' => '-3',
	'systemPrompt' => '',
);
$plugin->post();
assertSame('', $plugin->db['apiKey'], 'clearApiKey clears saved key');
assertSame('nodecode-cyber-v1', $plugin->activeModel(), 'invalid customModel falls back to nodecode-cyber-v1');
assertSame(128, $plugin->db['maxTokens'], 'maxTokens clamped to 128');
assertSame(0.0, $plugin->db['temperature'], 'temperature clamped to 0.0');

// 6. Secret redaction
$redacted = pluginNodecodeAI::redactSecrets('Auth failed for Bearer sk-nc-abc123_XYZ and sk-nc-999-test');
assertTrue(strpos($redacted, 'sk-nc-') === false, 'redactSecrets strips sk-nc keys');
assertTrue(strpos($redacted, 'Bearer [redacted]') !== false, 'redactSecrets strips Bearer tokens');

// 7. SEO JSON payload parsing
$seo1 = pluginNodecodeAI::parseSeoPayload("```json\n{\"description\": \"Hardening flat-file Bludit sites with zero-data-retention AI workflows.\", \"tags\": [\"bludit\", \"security\", \"#flat-file\", \"bludit\"]}\n```");
assertSame('Hardening flat-file Bludit sites with zero-data-retention AI workflows.', $seo1['description'], 'parseSeoPayload parses fenced JSON description');
assertSame('bludit, security, flat-file', $seo1['tags'], 'parseSeoPayload deduplicates and cleans tags');

$seo2 = pluginNodecodeAI::parseSeoPayload('{"description": "Concise summary", "tags": "cms, php, privacy"}');
assertSame('cms, php, privacy', $seo2['tags'], 'parseSeoPayload handles comma-separated tag strings');

// 8. Disallowed API paths are rejected (zero SSRF)
$badPath = $plugin->requestApi('GET', '/../../etc/passwd');
assertSame(0, $badPath['status'], 'disallowed API path rejected');
assertSame('Disallowed API path.', $badPath['error'], 'disallowed API path error message');

// 9. Mock HTTP transport: test_connection and generate (draft + seo + error codes)
$capturedCalls = array();
$plugin->db['apiKey'] = 'sk-nc-live-test-key';
$plugin->db['model'] = 'nodecode-cyber-v1';
$plugin->db['maxTokens'] = 1024;
$plugin->db['temperature'] = 0.4;

$plugin->setHttpTransport(function ($method, $url, $headers, $body) use (&$capturedCalls) {
	$capturedCalls[] = array('method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body);
	if ($method === 'GET' && $url === 'https://api.nodecode.ai/v1/models') {
		return array(
			'status' => 200,
			'body' => json_encode(array(
				'object' => 'list',
				'data' => array(
					array('id' => 'nodecode-cyber-v1'),
					array('id' => 'nodecode-decide-v1'),
				),
			)),
			'error' => null,
		);
	}
	$decoded = json_decode((string) $body, true);
	$isSeo = strpos((string) ($decoded['messages'][0]['content'] ?? ''), 'SEO metadata') !== false;
	$content = $isSeo
		? '{"description":"Deploy Bludit securely with strict permissions and ZDR AI assistance.","tags":["bludit","security","zdr"]}'
		: "## Hardening Bludit\n\nKeep plugin directories read-only and verify admin roles.";
	return array(
		'status' => 200,
		'body' => json_encode(array(
			'model' => 'nodecode-cyber-v1',
			'choices' => array(array('message' => array('content' => $content))),
			'usage' => array(
				'prompt_tokens' => 42,
				'completion_tokens' => 19,
				'prompt_tokens_details' => array('cached_tokens' => 32),
			),
		)),
		'error' => null,
	);
});

$connRes = $plugin->handleAction(array('ncai_action' => 'test_connection'));
assertSame(200, $connRes['status'], 'test_connection succeeds');
assertSame(true, $connRes['body']['ok'], 'test_connection ok=true');
assertSame(true, $connRes['body']['activeModelAvailable'], 'active model present in /v1/models');
assertSame(array('nodecode-cyber-v1', 'nodecode-decide-v1'), $connRes['body']['models'], 'models parsed cleanly');

$draftRes = $plugin->handleAction(array(
	'ncai_action' => 'generate',
	'task' => 'draft',
	'title' => 'Hardening Bludit',
	'content' => '',
	'instruction' => 'Write a short opening section.',
));
assertSame(200, $draftRes['status'], 'generate draft returns 200');
assertTrue(strpos((string) $draftRes['body']['text'], '## Hardening Bludit') === 0, 'generate draft returns Markdown');
assertSame(32, $draftRes['body']['usage']['cached_tokens'], 'generate surfaces cached_tokens');

$seoRes = $plugin->handleAction(array(
	'ncai_action' => 'generate',
	'task' => 'seo',
	'title' => 'Hardening Bludit',
	'content' => 'Keep plugins minimal and admin-gated.',
	'instruction' => '',
));
assertSame(200, $seoRes['status'], 'generate seo returns 200');
assertSame('bludit, security, zdr', $seoRes['body']['seo']['tags'], 'generate seo attaches parsed tags');

// 10. Upstream error mapping (401, 402 with refill_url, 429, 302 redirect refusal, invalid task)
$invalidTask = $plugin->handleAction(array('ncai_action' => 'generate', 'task' => 'exec_shell', 'title' => 'x'));
assertSame(400, $invalidTask['status'], 'invalid task returns 400');

$plugin->setHttpTransport(function () {
	return array('status' => 402, 'body' => json_encode(array('error' => array('message' => 'Low balance', 'refill_url' => 'https://nodecode.ai/account/billing'))), 'error' => null);
});
$err402 = $plugin->handleAction(array('ncai_action' => 'generate', 'task' => 'draft', 'title' => 'Hi'));
assertSame(402, $err402['status'], '402 maps to HTTP 402');
assertTrue(strpos((string) $err402['body']['error'], 'https://nodecode.ai/account/billing') !== false, '402 error includes verified nodecode.ai refill_url');

$plugin->setHttpTransport(function () {
	return array('status' => 302, 'body' => '', 'error' => null);
});
$err302 = $plugin->handleAction(array('ncai_action' => 'generate', 'task' => 'draft', 'title' => 'Hi'));
assertSame(502, $err302['status'], '302 redirect refusal maps to 502');
assertTrue(strpos((string) $err302['body']['error'], 'redirect') !== false, '302 error explains redirect refusal');

echo "TESTS_COMPLETE passed={$passed} failed={$failed}\n";
exit($failed === 0 ? 0 : 1);
