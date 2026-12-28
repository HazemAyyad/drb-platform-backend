<?php

namespace App\Support;

final class InstantSaleSentence
{
    public static function lines(string $text): array
    {
        $text = self::normalizeDigits($text);
        $parts = preg_split('/[،,؛;\r\n]+|\h+و\h+|\h+و(?=(?:ال)?(?:بريك|فرامل|فحمات|داخلي|تيوب|دعس|شاحن|بطاري|ضو|سلسل|كاوتش|كفر|طقم))/u', $text) ?: [];
        $lines = [];
        foreach ($parts as $part) {
            $raw = trim($part);
            $name = preg_replace('/^(?:(?:حط|حطلي|ضيف|ضيفلي|اضف|أضف|بدي|بدّي|اعطيني|أعطيني|بيعني|add)\h+)+/iu', '', $raw) ?? $raw;
            $name = trim(preg_replace('/(?:^|\h)و?(?:الدفع|دفع)\h+(?:كاش|نقدي|نقدا|نقداً|بطاقة|بالكاش)(?:\h*)$/u', '', $name) ?? $name);
            if ($name === '') {
                continue;
            }
            $quantity = 1;
            foreach ([
                '/^(?:عدد|كمية|qty|quantity)\h*[:：]?\h*(\d+)\h*/iu',
                '/[xX×]\h*(\d+)\h*$/u',
                '/(\d+)\h*(?:حبة|حبه|قطع|قطعة|قطعه)\h*$/u',
                '/^(\d{1,3})\h*(?:[xX×]\h*|\h+(?!(?:واط|وات|فولت|w|v)(?:\h|$)))(?=\p{L})/iu',
            ] as $pattern) {
                if (preg_match($pattern, $name, $match)) {
                    $quantity = (int) $match[1];
                    $name = trim(preg_replace($pattern, '', $name, 1) ?? $name);
                    break;
                }
            }
            if ($quantity === 1 && preg_match('/^(داخليتين|بطاريتين|عجلتين|سلسلتين|دعستين|بريكين|شاحنين|كفرين)(?=\h|$)/u', $name, $dual)) {
                $quantity = 2;
                $singular = match ($dual[1]) {
                    'داخليتين' => 'داخلية', 'بطاريتين' => 'بطارية', 'عجلتين' => 'عجلة',
                    'سلسلتين' => 'سلسلة', 'دعستين' => 'دعسة', 'بريكين' => 'بريك',
                    'شاحنين' => 'شاحن', 'كفرين' => 'كفر',
                };
                $name = $singular.substr($name, strlen($dual[1]));
            }
            if ($name !== '') {
                $lines[] = ['raw_line' => $raw, 'search_text' => $name, 'quantity' => $quantity];
            }
        }

        return $lines;
    }

    public static function normalizeDigits(string $text): string
    {
        return strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
    }
}
