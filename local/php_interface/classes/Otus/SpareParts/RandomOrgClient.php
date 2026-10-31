<?php

declare(strict_types=1);

namespace Otus\SpareParts;

use Bitrix\Main\Localization\Loc;
use RuntimeException;

/** Единственный рабочий источник остатков; без локального генератора и запасных API. */
final class RandomOrgClient implements QuantitySource
{
    public const URL = 'https://www.random.org/integers/?num=1&min=0&max=10&col=1&base=10&format=plain&rnd=new';

    /**
     * Запрашивает одно число в Random.org по HTTPS через cURL.
     *
     * Использует IPv4 и проверку TLS: до 5 секунд на подключение и до 15 на весь запрос.
     * Размер ответа ограничен 1024 байтами.
     * Ошибка запроса передаётся вызывающему коду как исключение.
     * cURL сохранён для принудительного IPv4 и общего таймаута CURLOPT_TIMEOUT:
     * HttpClient установленной версии D7 ограничивает подключение и медленное чтение,
     * но не предоставляет равноценного ограничения полной длительности запроса.
     *
     * @return int Текущее количество запчасти от 0 до 10 включительно.
     *
     * @throws RuntimeException Если cURL недоступен, запрос завершился ошибкой или ответ некорректен.
     */
    public function fetch(): int
    {
        Loc::loadMessages(__FILE__);
        if (!extension_loaded('curl')) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_RANDOM_CURL'));
        }
        $handle = curl_init(self::URL);
        $body = '';
        curl_setopt_array($handle, [
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'Otus-SpareParts/1.0',
            CURLOPT_HTTPHEADER => ['Accept: text/plain', 'Cache-Control: no-cache'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 1024) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        try {
            $ok = curl_exec($handle);
            $status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
            if ($ok === false) {
                throw new RuntimeException((string)Loc::getMessage('OTUS_SP_RANDOM_NETWORK', [
                    '#ERROR#' => curl_error($handle),
                ]));
            }
            if ($status !== 200) {
                throw new RuntimeException((string)Loc::getMessage('OTUS_SP_RANDOM_HTTP', [
                    '#STATUS#' => $status,
                ]));
            }
            return self::parse($body);
        } finally {
            curl_close($handle);
        }
    }

    /**
     * Проверяет текстовый ответ Random.org и преобразует его в количество.
     *
     * Удаляет пробельные символы по краям. Принимает только запись целого числа
     * от 0 до 10 без знака, дробной части и ведущих нулей.
     *
     * @param string $body Тело HTTP-ответа источника.
     *
     * @return int Проверенное количество от 0 до 10 включительно.
     *
     * @throws RuntimeException Если ответ не соответствует допустимому формату.
     */
    public static function parse(string $body): int
    {
        Loc::loadMessages(__FILE__);
        $value = trim($body);
        if (!preg_match('/^(?:[0-9]|10)$/D', $value)) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_RANDOM_INVALID'));
        }
        return (int)$value;
    }
}
