<?php

namespace App\Support\Seo;

/**
 * Fits a page title into the length search results show. A title of the
 * form "Dish (Book, 1864, no. 2)" keeps the dish, the year and the number
 * and shortens the book name; anything else is cut at a word.
 */
final class TitleFit
{
    public static function fit(string $title, int $max = 65): string
    {
        if (mb_strlen($title) <= $max) {
            return $title;
        }
        if (preg_match('/^(.+?) \((.+?)((?:, \d{4})?(?:, no\. \d+)?)\)$/u', $title, $m) === 1) {
            [, $dish, $book, $tail] = $m;
            $room = $max - mb_strlen($dish) - mb_strlen($tail) - 4; // " (", "…", ")"
            if ($room >= 8) {
                return $dish.' ('.self::cut($book, $room).'…'.$tail.')';
            }
            // No room for the book: keep the dish and the year / number.
            $marks = ltrim($tail, ', ');
            if ($marks !== '') {
                $short = $dish.' ('.$marks.')';

                return mb_strlen($short) <= $max ? $short
                    : self::cut($dish, $max - mb_strlen($marks) - 4).'… ('.$marks.')';
            }
        }

        return self::cut($title, $max - 1).'…';
    }

    private static function cut(string $text, int $length): string
    {
        $head = mb_substr($text, 0, $length + 1);
        $space = mb_strrpos($head, ' ');
        $head = $space !== false && $space > $length / 2 ? mb_substr($head, 0, $space) : mb_substr($text, 0, $length);

        return rtrim($head, ' ,;:(');
    }
}
