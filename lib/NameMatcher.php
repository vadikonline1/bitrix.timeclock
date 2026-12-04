<?php

namespace Bitrix\Timeclock;

class NameMatcher
{
    /**
     * @param  array<int, array{ID:int,NAME:string,EMAIL?:string}>  $users
     * @return array<int, array{user:array,score:int}>
     */
    public function suggestions(string $acsName, array $users, int $limit = 3): array
    {
        $results = [];

        foreach ($users as $user) {
            $score = $this->score($acsName, (string) $user['NAME'], (string) ($user['EMAIL'] ?? ''));
            if ($score >= 45) {
                $results[] = ['user' => $user, 'score' => $score];
            }
        }

        usort($results, static fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_slice($results, 0, $limit);
    }

    public function score(string $acsName, string $userName, string $email = ''): int
    {
        $acs = $this->normalize($acsName);
        $name = $this->normalize($userName);
        $reversed = implode(' ', array_reverse(explode(' ', $name)));

        similar_text($acs, $name, $direct);
        similar_text($acs, $reversed, $swapped);
        $score = (int) round(max($direct, $swapped));

        $acsTokens = array_values(array_filter(explode(' ', $acs)));
        $nameTokens = array_values(array_filter(explode(' ', $reversed)));
        $common = array_intersect($acsTokens, $nameTokens);

        if ($acsTokens !== [] && count($common) === count($acsTokens)) {
            $score = max($score, 88);
        }

        if ($email !== '') {
            $local = $this->normalize(explode('@', $email)[0]);
            $oriented = implode('', $acsTokens);
            if ($local !== '' && (str_contains($oriented, $local) || str_contains($local, $oriented))) {
                $score = max($score, 80);
            }
        }

        return min(100, $score);
    }

    private function normalize(string $value): string
    {
        $value = mb_strtolower($value);
        $transliterated = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if ($transliterated !== false) {
            $value = $transliterated;
        }

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $value) ?? '');
    }
}
