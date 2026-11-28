<?php

declare(strict_types=1);

use Bitrix\Crm\Integration\UI\EntityEditor\DefaultEntityConfigFactory;
use Bitrix\Main\Loader;
use Bitrix\Rest\AppTable;
use Otus\LastCommunication\Application;
use Otus\LastCommunication\RestClient;
use function Otus\LastCommunication\message;

define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_CHECK', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
require_once __DIR__ . '/Application.php';
require_once __DIR__ . '/RestClient.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

if (!$USER->IsAdmin() || !check_bitrix_sessid() || $_SERVER['REQUEST_METHOD'] !== 'POST')
{
	http_response_code(403);
	exit(json_encode(['error' => message('LC_ACCESS_DENIED')], JSON_UNESCAPED_UNICODE));
}

try
{
	$settings = require __DIR__ . '/settings.php';
	foreach (['portal_url', 'app_url'] as $key)
	{
		$url = parse_url($settings[$key]);
		if (!in_array($url['scheme'] ?? '', ['http', 'https'], true) || empty($url['host'])
			|| isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment']))
		{
			throw new RuntimeException(message('LC_CONFIG_INVALID'));
		}
	}
	$accessToken = $_POST['access_token'] ?? null;
	if (!is_string($accessToken) || $accessToken === '')
	{
		throw new RuntimeException(message('LC_OPEN_IN_PORTAL'));
	}
	$client = new RestClient($settings['portal_url'], $accessToken);
	$info = $client->call('app.info');
	Loader::requireModule('rest');
	Loader::requireModule('crm');
	$localApp = AppTable::getById((int)($info['ID'] ?? 0))->fetch();
	$indexUrl = rtrim($settings['app_url'], '/') . '/index.php';
	if (!$localApp || $localApp['STATUS'] !== AppTable::STATUS_LOCAL || $localApp['URL'] !== $indexUrl)
	{
		throw new RuntimeException(message('LC_WRONG_APP'));
	}

	// Ядро используется только установщиком: для штатного вида формы и токена своего приложения.
	// Создание поля, изменение карточки и регистрация события выполняются через REST.
	$layout = DefaultEntityConfigFactory::create(CCrmOwnerType::Contact)?->get() ?? [];
	$state = [
		'portal_url' => rtrim($settings['portal_url'], '/'),
		'application_token' => CRestUtil::getApplicationToken($localApp),
	];
	$directory = dirname(__DIR__, 2) . '/php_interface/var';
	if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory))
	{
		throw new RuntimeException(message('LC_SAVE_FAILED'));
	}
	$stateFile = $directory . '/last-communication.php';
	$content = "<?php\nreturn " . var_export($state, true) . ";\n";
	$temporaryFile = $directory . '/.last-communication-' . bin2hex(random_bytes(8)) . '.php';
	try
	{
		if (file_put_contents($temporaryFile, $content, LOCK_EX) === false || !rename($temporaryFile, $stateFile))
		{
			throw new RuntimeException(message('LC_SAVE_FAILED'));
		}
	}
	finally
	{
		if (is_file($temporaryFile))
		{
			unlink($temporaryFile);
		}
	}
	if (function_exists('opcache_invalidate'))
	{
		opcache_invalidate($stateFile, true);
	}

	$app = new Application($client->call(...));
	$app->install(rtrim($settings['app_url'], '/') . '/handler.php', (int)$USER->GetID(), $layout);
	echo json_encode(['result' => message('LC_INSTALLED')], JSON_UNESCAPED_UNICODE);
}
catch (Throwable $exception)
{
	http_response_code(500);
	error_log(message('LC_LOG_ERROR', ['#ERROR#' => $exception->getMessage()]));
	echo json_encode(['error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
}
