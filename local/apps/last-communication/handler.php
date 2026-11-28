<?php

declare(strict_types=1);

use Otus\LastCommunication\Application;
use Otus\LastCommunication\RestClient;
use function Otus\LastCommunication\message;

require_once __DIR__ . '/Application.php';
require_once __DIR__ . '/RestClient.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

try
{
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST')
	{
		http_response_code(405);
		header('Allow: POST');
		exit(json_encode(['error' => message('LC_BAD_REQUEST')], JSON_UNESCAPED_UNICODE));
	}

	$stateFile = dirname(__DIR__, 2) . '/php_interface/var/last-communication.php';
	if (!is_file($stateFile))
	{
		throw new RuntimeException(message('LC_NOT_CONFIGURED'));
	}
	$state = require $stateFile;
	$auth = is_array($_POST['auth'] ?? null) ? $_POST['auth'] : [];
	$token = $auth['application_token'] ?? null;
	if (!is_string($token) || $token === '' || !hash_equals($state['application_token'], $token))
	{
		http_response_code(403);
		exit(json_encode(['error' => message('LC_ACCESS_DENIED')], JSON_UNESCAPED_UNICODE));
	}

	if (!is_string($_POST['event'] ?? null) || strtoupper($_POST['event']) !== Application::EVENT_NAME)
	{
		exit(json_encode(['result' => 'ignored']));
	}
	$activityId = filter_var($_POST['data']['FIELDS']['ID'] ?? null, FILTER_VALIDATE_INT, [
		'options' => ['min_range' => 1],
	]);
	if ($activityId === false)
	{
		http_response_code(400);
		exit(json_encode(['error' => message('LC_BAD_REQUEST')], JSON_UNESCAPED_UNICODE));
	}
	if (!is_string($auth['access_token'] ?? null) || $auth['access_token'] === '')
	{
		throw new RuntimeException(message('LC_NO_ACCESS_TOKEN'));
	}

	$client = new RestClient($state['portal_url'], $auth['access_token']);
	$app = new Application($client->call(...));
	echo json_encode(['result' => $app->onActivityAdd($activityId)], JSON_UNESCAPED_UNICODE);
}
catch (Throwable $exception)
{
	error_log(message('LC_LOG_ERROR', ['#ERROR#' => $exception->getMessage()]));
	http_response_code(500);
	echo json_encode(['error' => message('LC_HANDLER_FAILED')], JSON_UNESCAPED_UNICODE);
}
