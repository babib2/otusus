<?php

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Web\Json;
use Otus\Booking18\Booking;

$APPLICATION->RestartBuffer();
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

try {
    if (!$USER->IsAdmin()) {
        http_response_code(403);
        throw new RuntimeException('Доступ разрешён только администратору.');
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        throw new RuntimeException('Используйте POST-запрос.');
    }
    if (!check_bitrix_sessid()) {
        http_response_code(403);
        throw new RuntimeException('Сессия истекла. Обновите страницу.');
    }

    $id = Booking::create($_POST);
    echo Json::encode(['success' => true, 'id' => $id]);
} catch (InvalidArgumentException | RuntimeException $exception) {
    echo Json::encode(['success' => false, 'error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    http_response_code(500);
    AddMessage2Log((string)$exception, 'otus.booking18');
    echo Json::encode(['success' => false, 'error' => 'Ошибка сервера. Попробуйте ещё раз.']);
}
exit;
