<?php

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

if (!$USER->IsAdmin()) {
    http_response_code(403);
    exit('Учебная страница доступна только администратору.');
}

try {
    $ids = \Otus\Booking18\Booking::iblocks();
    LocalRedirect('/services/lists/' . $ids['doctors'] . '/view/0/');
} catch (RuntimeException $exception) {
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/header.php';
    ShowError($exception->getMessage());
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php';
}
