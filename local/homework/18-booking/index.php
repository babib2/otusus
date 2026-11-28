<?php

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/header.php';

use Otus\Booking18\Booking;
use Otus\Booking18\ProceduresProperty;

$APPLICATION->SetTitle('Бронирование процедур');
if (!$USER->IsAdmin()) {
    ShowError('Учебная страница доступна только администратору.');
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php';
    return;
}

try {
    $ids = Booking::iblocks();
} catch (RuntimeException $exception) {
    ShowError($exception->getMessage());
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php';
    return;
}

ProceduresProperty::loadAssets();
$userType = CIBlockProperty::GetUserType('Otus18Procedures');
$doctors = CIBlockElement::GetList(['NAME' => 'ASC'], [
    'IBLOCK_ID' => $ids['doctors'], 'ACTIVE' => 'Y', 'CHECK_PERMISSIONS' => 'Y',
], false, false, ['ID', 'IBLOCK_ID', 'NAME']);
?>
<div class="otus18-booking">
    <p>Выберите процедуру у нужного врача и заполните форму записи.</p>
    <p>Время записи указывается в часовом поясе <?= htmlspecialcharsbx(date_default_timezone_get()) ?>.</p>
    <?php while ($doctor = $doctors->Fetch()): ?>
        <section class="otus18-doctor">
            <h2><?= htmlspecialcharsbx($doctor['NAME']) ?></h2>
            <div class="otus18-procedures">
                <?php
                $html = '';
                $properties = CIBlockElement::GetProperty($ids['doctors'], $doctor['ID'], ['sort' => 'asc'], ['CODE' => 'PROCEDURES']);
                while ($property = $properties->Fetch()) {
                    if ((int)$property['VALUE'] > 0) {
                        $html .= call_user_func($userType['GetPublicViewHTML'], $property, ['VALUE' => $property['VALUE']], [
                            'DOCTOR_ID' => $doctor['ID'], 'DOCTOR_NAME' => $doctor['NAME'],
                        ]);
                    }
                }
                echo $html !== '' ? $html : '<span>У врача пока нет доступных процедур.</span>';
                ?>
            </div>
        </section>
    <?php endwhile; ?>
    <p><a href="/bitrix/admin/iblock_element_admin.php?type=<?= Booking::TYPE ?>&amp;IBLOCK_ID=<?= $ids['bookings'] ?>&amp;lang=ru&amp;find_section_section=0">Открыть список «Бронирование»</a></p>
    <p><a href="/bitrix/admin/iblock_element_admin.php?type=<?= Booking::TYPE ?>&amp;IBLOCK_ID=<?= $ids['doctors'] ?>&amp;lang=ru&amp;find_section_section=0">Настроить врачей и их процедуры</a></p>
</div>
<?php require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php'; ?>
