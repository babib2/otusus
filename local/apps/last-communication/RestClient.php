<?php

declare(strict_types=1);

namespace Otus\LastCommunication;

use RuntimeException;

require_once __DIR__ . '/messages.php';

/** Минимальный REST-клиент с OAuth-токеном текущего запроса. */
final class RestClient
{
	/**
	 * Сохраняет доверенный адрес портала и токен доступа, выданный приложению.
	 *
	 * @param string $portalUrl Адрес из серверных настроек, а не из входящего события.
	 * @param string $accessToken Токен доступа, полученный при установке или доставке события.
	 */
	public function __construct(private string $portalUrl, private string $accessToken)
	{
	}

	/**
	 * Вызывает REST-метод и сообщает об ошибках транспорта, формата ответа и API через исключения.
	 *
	 * @param string $method Имя REST-метода.
	 * @param array $parameters Параметры метода.
	 * @return mixed Значение result из ответа Битрикс24.
	 * @throws RuntimeException При ошибке запроса, неверном формате ответа или ошибке REST.
	 */
	public function call(string $method, array $parameters = []): mixed
	{
		$parameters['auth'] = $this->accessToken;
		$curl = curl_init(rtrim($this->portalUrl, '/') . '/rest/' . $method . '.json');
		curl_setopt_array($curl, [
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => http_build_query($parameters),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT => 20,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
		]);
		$body = curl_exec($curl);
		$status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
		curl_close($curl);
		if ($body === false)
		{
			throw new RuntimeException(message('LC_TRANSPORT_FAILED', ['#METHOD#' => $method]));
		}

		$response = json_decode($body, true);
		if (!is_array($response))
		{
			throw new RuntimeException(message('LC_INVALID_RESPONSE', ['#METHOD#' => $method]));
		}
		if (array_key_exists('error', $response) || $status < 200 || $status >= 300)
		{
			throw new RuntimeException(message('LC_REST_FAILED', [
				'#METHOD#' => $method,
				'#CODE#' => (string)($response['error'] ?? $status),
			]));
		}
		if (!array_key_exists('result', $response))
		{
			throw new RuntimeException(message('LC_INVALID_RESPONSE', ['#METHOD#' => $method]));
		}
		if ($response['result'] === false)
		{
			throw new RuntimeException(message('LC_REST_FAILED', ['#METHOD#' => $method, '#CODE#' => 'RESULT_FALSE']));
		}

		return $response['result'];
	}
}
