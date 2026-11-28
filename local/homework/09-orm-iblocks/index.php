<?php

use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;
use Otus\Homework09\LessonRepository;

define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_CHECK', true);
// Права доступа проверяются ниже, до чтения данных задания.
define('NOT_CHECK_PERMISSIONS', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
require_once __DIR__ . '/bootstrap.php';

$request = Application::getInstance()->getContext()->getRequest();
$isAdmin = $USER->IsAdmin();
$error = '';
$items = [];
$hasNext = false;
$page = max(1, min((int)$request->getQuery('page'), 10000));
$useCache = $request->getQuery('cache') !== 'N';
$pageSuffix = $useCache ? '' : '&cache=N';

if (!$isAdmin)
{
	http_response_code(403);
}
else
{
	try
	{
		$repository = new LessonRepository();
		$result = $repository->getPage($page, $useCache);
		$items = $result['items'];
		$hasNext = $result['hasNext'];
	}
	catch (Throwable $exception)
	{
		$error = Loc::getMessage('OTUS_HW09_ERROR', ['#ERROR#' => $exception->getMessage()]);
	}
}

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialcharsbx(LANGUAGE_ID) ?>">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?= htmlspecialcharsbx(Loc::getMessage('OTUS_HW09_TITLE')) ?></title>
	<link rel="stylesheet" href="style.css">
</head>
<body>
<main class="hw09">
	<h1><?= htmlspecialcharsbx(Loc::getMessage('OTUS_HW09_TITLE')) ?></h1>
	<?php if (!$isAdmin): ?>
		<p role="alert"><?= htmlspecialcharsbx(Loc::getMessage('OTUS_HW09_ACCESS_DENIED')) ?></p>
		<a href="/auth/?backurl=%2Flocal%2Fhomework%2F09-orm-iblocks%2F">
			<?= htmlspecialcharsbx(Loc::getMessage('OTUS_HW09_SIGN_IN')) ?>
		</a>
	<?php else: ?>
		<p><?= htmlspecialcharsbx(Loc::getMessage('OTUS_HW09_INTRO')) ?></p>
		<?php if ($error !== ''): ?>
			<p class="hw09-error" role="alert"><?= htmlspecialcharsbx($error) ?></p>
		<?php else: ?>
			<p><?= htmlspecialcharsbx(Loc::getMessage('OTUS_HW09_CACHE_NOTE')) ?></p>
			<a href="?page=<?= $page ?>&amp;cache=<?= $useCache ? 'N' : 'Y' ?>">
				<?= htmlspecialcharsbx(Loc::getMessage($useCache ? 'OTUS_HW09_NO_CACHE' : 'OTUS_HW09_WITH_CACHE')) ?>
			</a>
			<?php if (!$items): ?>
				<p><?= htmlspecialcharsbx(Loc::getMessage('OTUS_HW09_EMPTY')) ?></p>
			<?php else: ?>
				<div class="hw09-table">
					<table>
						<caption><?= htmlspecialcharsbx(Loc::getMessage('OTUS_HW09_INTRO')) ?></caption>
						<thead><tr>
							<?php foreach (['ID', 'LESSON', 'COURSE', 'HOURS', 'LEVEL', 'TEACHER',
								'SPECIALIZATION', 'EXPERIENCE', 'SEATS', 'PRICE', 'TOTAL_PRICE'] as $column): ?>
								<th scope="col"><?= htmlspecialcharsbx(Loc::getMessage('OTUS_HW09_' . $column)) ?></th>
							<?php endforeach; ?>
						</tr></thead>
						<tbody>
						<?php foreach ($items as $item): ?>
							<tr>
								<?php foreach (['ID', 'TITLE', 'COURSE_NAME', 'COURSE_HOURS', 'COURSE_LEVEL',
									'TEACHER_NAME', 'TEACHER_SPECIALIZATION', 'TEACHER_EXPERIENCE',
									'SEATS', 'PRICE', 'TOTAL_PRICE'] as $field): ?>
									<td><?= htmlspecialcharsbx((string)$item[$field]) ?></td>
								<?php endforeach; ?>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
			<nav>
				<?php if ($page > 1): ?>
					<a href="?page=<?= $page - 1 ?><?= htmlspecialcharsbx($pageSuffix) ?>">
						<?= htmlspecialcharsbx(Loc::getMessage('OTUS_HW09_PREVIOUS')) ?>
					</a>
				<?php endif; ?>
				<span><?= htmlspecialcharsbx(Loc::getMessage('OTUS_HW09_PAGE', ['#PAGE#' => $page])) ?></span>
				<?php if ($hasNext && $page < 10000): ?>
					<a href="?page=<?= $page + 1 ?><?= htmlspecialcharsbx($pageSuffix) ?>">
						<?= htmlspecialcharsbx(Loc::getMessage('OTUS_HW09_NEXT')) ?>
					</a>
				<?php endif; ?>
			</nav>
		<?php endif; ?>
	<?php endif; ?>
</main>
</body>
</html>
<?php
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
