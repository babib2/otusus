<?php

declare(strict_types=1);

use function Otus\LastCommunication\message;

define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_CHECK', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
require_once __DIR__ . '/messages.php';

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
if (!$USER->IsAdmin())
{
	http_response_code(403);
	exit(htmlspecialcharsbx(message('LC_OPEN_IN_PORTAL')));
}
?>
<!doctype html>
<html lang="ru">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?= htmlspecialcharsbx(message('LC_TITLE')) ?></title>
	<script src="https://api.bitrix24.com/api/v1/"></script>
</head>
<body>
	<h1><?= htmlspecialcharsbx(message('LC_TITLE')) ?></h1>
	<p><?= htmlspecialcharsbx(message('LC_DESCRIPTION')) ?></p>
	<p><?= htmlspecialcharsbx(message('LC_LAYOUT_NOTE')) ?></p>
	<button id="install" type="button" disabled><?= htmlspecialcharsbx(message('LC_INSTALL')) ?></button>
	<p id="status" role="status"></p>
	<script>
		const messages = <?= json_encode([
			'installing' => message('LC_INSTALLING'),
			'openInPortal' => message('LC_OPEN_IN_PORTAL'),
			'invalidResponse' => message('LC_BAD_REQUEST'),
		], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
		const button = document.getElementById('install');
		const status = document.getElementById('status');
		if (typeof BX24 === 'undefined' || window.parent === window)
		{
			status.textContent = messages.openInPortal;
		}
		else
		{
			BX24.init(function () {
				button.disabled = false;
			});
		}
		button.addEventListener('click', async function () {
			button.disabled = true;
			status.textContent = messages.installing;
			try
			{
				const auth = BX24.getAuth();
				const response = await fetch('install.php', {
					method: 'POST',
					body: new URLSearchParams({
						sessid: <?= json_encode(bitrix_sessid()) ?>,
						access_token: auth.access_token,
					}),
				});
				const result = await response.json();
				if (!response.ok || result.error || !result.result)
				{
					throw new Error(result.error || messages.invalidResponse);
				}
				status.textContent = result.result;
				BX24.installFinish();
			}
			catch (error)
			{
				status.textContent = error.message;
			}
			finally
			{
				button.disabled = false;
			}
		});
	</script>
</body>
</html>
