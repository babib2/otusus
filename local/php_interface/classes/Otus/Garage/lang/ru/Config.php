<?php

/**
 * Русские языковые фразы гаража, установки справочника и контроля незакрытых заказов.
 *
 * Загружаются через Config::message(); фразы интерфейса передаются в JavaScript через Config::messages().
 *
 * @var array<string, string> $MESS Сообщения с префиксом OTUS_GARAGE_ и маркерами подстановок.
 */

$MESS['OTUS_GARAGE_TAB'] = 'Гараж';
$MESS['OTUS_GARAGE_CAR'] = 'Автомобиль';
$MESS['OTUS_GARAGE_DIRECTORY'] = 'Справочник автомобилей';
$MESS['OTUS_GARAGE_TYPE'] = 'Автомобили';
$MESS['OTUS_GARAGE_OWNER'] = 'Владелец (контакт)';
$MESS['OTUS_GARAGE_BRAND'] = 'Марка';
$MESS['OTUS_GARAGE_MODEL'] = 'Модель';
$MESS['OTUS_GARAGE_NUMBER'] = 'Номер';
$MESS['OTUS_GARAGE_YEAR'] = 'Год';
$MESS['OTUS_GARAGE_COLOR'] = 'Цвет';
$MESS['OTUS_GARAGE_MILEAGE'] = 'Пробег';
$MESS['OTUS_GARAGE_EXTERNALID'] = 'Внешний ID';
$MESS['OTUS_GARAGE_ADD'] = 'Добавить автомобиль';
$MESS['OTUS_GARAGE_EDIT'] = 'Изменить';
$MESS['OTUS_GARAGE_SAVE'] = 'Сохранить';
$MESS['OTUS_GARAGE_CANCEL'] = 'Отмена';
$MESS['OTUS_GARAGE_CLOSE'] = 'Закрыть';
$MESS['OTUS_GARAGE_MORE'] = 'Показать ещё';
$MESS['OTUS_GARAGE_EMPTY'] = 'В гараже пока нет автомобилей.';
$MESS['OTUS_GARAGE_NO_HISTORY'] = 'Доступных обращений по этому автомобилю пока нет.';
$MESS['OTUS_GARAGE_LOADING'] = 'Загрузка…';
$MESS['OTUS_GARAGE_ERROR'] = 'Не удалось выполнить запрос. Обновите страницу и повторите попытку.';
$MESS['OTUS_GARAGE_TITLE'] = 'Название';
$MESS['OTUS_GARAGE_CREATED'] = 'Дата создания';
$MESS['OTUS_GARAGE_STAGE'] = 'Стадия';
$MESS['OTUS_GARAGE_ASSIGNED'] = 'Ответственный';
$MESS['OTUS_GARAGE_AMOUNT'] = 'Сумма';
$MESS['OTUS_GARAGE_PARTS'] = 'Запчасти';
$MESS['OTUS_GARAGE_NO_PARTS'] = 'Запчасти не указаны';
$MESS['OTUS_GARAGE_CHOOSE'] = 'Выберите автомобиль клиента';
$MESS['OTUS_GARAGE_LINK'] = 'Связать со сделкой';
$MESS['OTUS_GARAGE_UNLINK'] = 'Без автомобиля';
$MESS['OTUS_GARAGE_SAVED'] = 'Сохранено';
$MESS['OTUS_GARAGE_KM'] = 'км';
$MESS['OTUS_GARAGE_HISTORY'] = 'История обращений';
$MESS['OTUS_GARAGE_DENIED'] = 'Запись не найдена или недостаточно прав для доступа.';
$MESS['OTUS_GARAGE_NOT_INSTALLED'] = 'Справочник автомобилей не установлен.';
$MESS['OTUS_GARAGE_ADMIN'] = 'Установка доступна только администратору.';
$MESS['OTUS_GARAGE_FIELD_FAILED'] = 'Не удалось установить поле #FIELD#: #ERROR#';
$MESS['OTUS_GARAGE_FIELD_CONFLICT'] = 'Поле #FIELD# уже существует с несовместимыми настройками.';
$MESS['OTUS_GARAGE_OWNER_REQUIRED'] = 'Выберите существующего клиента-физлицо.';
$MESS['OTUS_GARAGE_CAR_REQUIRED'] = 'Укажите марку, модель и номер автомобиля.';
$MESS['OTUS_GARAGE_YEAR_INVALID'] = 'Укажите год выпуска от 1886 до следующего года.';
$MESS['OTUS_GARAGE_MILEAGE_INVALID'] = 'Пробег должен быть целым неотрицательным числом.';
$MESS['OTUS_GARAGE_WRONG_OWNER'] = 'Автомобиль должен принадлежать одному из контактов сделки.';
$MESS['OTUS_GARAGE_CONTACT_REQUIRED'] = 'Сначала укажите контакт в сделке.';
$MESS['OTUS_GARAGE_TEXT_LONG'] = 'Значения полей автомобиля не должны превышать 255 символов.';
$MESS['OTUS_GARAGE_POPUP_TITLE'] = '#CAR# — #NUMBER# (#CONTACT#)';
$MESS['OTUS_GARAGE_METHOD'] = 'Недопустимый запрос.';
$MESS['OTUS_GARAGE_SESSION'] = 'Сессия истекла. Обновите страницу.';
$MESS['OTUS_GARAGE_OPEN_ORDER_EXISTS'] =
    'По этому автомобилю есть незакрытый заказ-наряд. Сначала закройте предыдущие заказы.';
$MESS['OTUS_GARAGE_OPEN_ORDER_BUSY'] =
    'Заказ по этому автомобилю уже сохраняется. Повторите попытку после завершения операции.';
$MESS['OTUS_GARAGE_OPEN_ORDER_NOTIFY_FAILED'] =
    'По автомобилю есть незакрытый заказ-наряд. Сохранение запрещено; уведомить ответственного не удалось.';
$MESS['OTUS_GARAGE_OPEN_ORDER_NOTIFICATION'] =
    'Заблокирована попытка создать или открыть ещё один заказ по автомобилю из вашего '
    . '[URL=#URL#]заказ-наряда №#ID#[/URL]. Сначала необходимо закрыть незакрытые заказы по этому автомобилю.';
