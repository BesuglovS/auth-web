<?php
/**
 * Справочник типов заданий ОГЭ по информатике.
 *
 * Используется админкой попыток и таблицей результатов класса, чтобы
 * коды (oge1 … oge16) и человекочитаемые названия не расходились.
 */
class OgeTasks
{
    /** @return array<string,string> код => подпись */
    public static function labels(): array
    {
        return [
            'oge1' => '1. Информационный объём',
            'oge2' => '2. Декодирование сообщений',
            'oge3' => '3. Истинность высказывания',
            'oge4' => '4. Анализ модели объектов',
            'oge5' => '5. Анализ алгоритмов',
            'oge6' => '6. Анализ программы',
            'oge7' => '7. Составление URL',
            'oge8' => '8. Множества и круги Эйлера',
            'oge9' => '9. Анализ схем и графов',
            'oge10' => '10. Системы счисления',
            'oge11' => '11. Информационный поиск',
            'oge12' => '12. Файловая система',
            'oge131' => '13.1. Презентация',
            'oge132' => '13.2. Текстовый документ',
            'oge14' => '14. Электронная таблица',
            'oge15' => '15. Программа для исполнителя',
            'oge16' => '16. Программа на Python',
        ];
    }

    /** @return string[] */
    public static function codes(): array
    {
        return array_keys(self::labels());
    }

    public static function label(string $code): string
    {
        return self::labels()[$code] ?? $code;
    }

    /**
     * Короткая подпись для узкой колонки: «13.1. Презентация» →
     * ['13.1', 'Презентация'], «1. Информационный объём» → ['1', 'Информационный объём'].
     *
     * @return array{0:string,1:string}
     */
    public static function shortLabel(string $code): array
    {
        $label = self::label($code);
        $parts = explode('. ', $label, 2);
        return [$parts[0], $parts[1] ?? ''];
    }
}
