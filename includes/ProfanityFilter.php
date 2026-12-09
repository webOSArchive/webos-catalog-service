<?php
/**
 * ProfanityFilter - whole-word profanity check for review comments.
 *
 * Words come from profanity-words.txt (one per line). Matching is on whole words
 * after normalising case, leetspeak (f*ck-style obfuscation with digits/symbols),
 * repeated letters and common suffixes, so "assess" or "Scunthorpe" never match.
 * Spaced-out letters ("f u c k") are rejoined and checked too.
 */
class ProfanityFilter {
    private $words;

    public function __construct($listPath = null) {
        $listPath = $listPath ?: __DIR__ . '/profanity-words.txt';
        $this->words = [];
        if (is_readable($listPath)) {
            foreach (file($listPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = strtolower(trim($line));
                if ($line !== '' && $line[0] !== '#') {
                    $this->words[$line] = true;
                }
            }
        }
    }

    /** True if $text contains a listed word. */
    public function containsProfanity($text) {
        return $this->firstMatch($text) !== null;
    }

    /** The first listed word found (for logging), or null. */
    public function firstMatch($text) {
        $text = (string)$text;
        if ($text === '' || !$this->words) {
            return null;
        }
        $t = strtolower($text);
        if (strpos($t, '*') !== false && ($m = $this->maskedMatch($t)) !== null) {
            return $m;
        }
        $t = strtr($t, ['@' => 'a', '$' => 's', '!' => 'i', '0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't']);
        $t = preg_replace('/(.)\1{2,}/u', '$1$1', $t);   // fuuuuck -> fuuck
        $tokens = preg_split('/[^a-z]+/', $t, -1, PREG_SPLIT_NO_EMPTY);

        // Rejoin runs of single letters: "f u c k" / "f.u.c.k".
        $joined = '';
        foreach ($tokens as $i => $tok) {
            if (strlen($tok) === 1) {
                $joined .= $tok;
            } else {
                if (strlen($joined) > 1) { $tokens[] = $joined; }
                $joined = '';
            }
        }
        if (strlen($joined) > 1) { $tokens[] = $joined; }

        foreach ($tokens as $tok) {
            foreach ($this->variants($tok) as $v) {
                if (isset($this->words[$v])) {
                    return $v;
                }
            }
        }
        return null;
    }

    /** Masked words like "f***" / "sh*t": each * stands for exactly one letter. */
    private function maskedMatch($t) {
        foreach (preg_split('/\s+/', $t, -1, PREG_SPLIT_NO_EMPTY) as $raw) {
            $raw = preg_replace('/[^a-z*]/', '', strtr($raw, ['@' => 'a', '$' => 's', '0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's']));
            if (strpos($raw, '*') === false || strlen(str_replace('*', '', $raw)) < 1) {
                continue;
            }
            $re = '/^' . str_replace('\*', '[a-z]', preg_quote($raw, '/')) . '$/';
            foreach ($this->words as $w => $_) {
                if (strlen($w) === strlen($raw) && preg_match($re, $w)) {
                    return $w;
                }
            }
        }
        return null;
    }

    /** Token plus de-doubled and suffix-stripped forms. */
    private function variants($tok) {
        $out = [$tok];
        $dedup = preg_replace('/(.)\1/', '$1', $tok);
        $out[] = $dedup;
        foreach ([$tok, $dedup] as $base) {
            foreach (['s', 'es', 'ed', 'ing'] as $suf) {
                $n = strlen($suf);
                if (strlen($base) > $n + 2 && substr($base, -$n) === $suf) {
                    $out[] = substr($base, 0, -$n);
                }
            }
        }
        return array_unique($out);
    }
}
