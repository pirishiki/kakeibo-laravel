<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * 自動バックアップの置き場（backups フォルダ）を見て、ホームのお知らせの文を決める（画面設計書 5.2「自動バックアップのお知らせ」）。
 * 読むだけで、書かない・直さない。どの読み方で失敗しても例外を出さない（この部品のせいで、ホームが開けなくならないように）
 */
class BackupFolder
{
    private const README = 'README の「8. データベースのバックアップと、元に戻す」';

    private const HINT = 'PC を起動した直後なら、数分後に開き直してください。消えないときは、'.self::README.'を見てください。';

    /** 1 つのファイルで読むのは、終わりのこのバイト数だけ */
    private const TAIL_BYTES = 4096;

    public function __construct(private readonly string $directory) {}

    /**
     * 直下にあるものの名前の一覧。フォルダがなければ空、あるのに読めなければ null。
     * ホームの「今日」を決める前に呼ぶ（あとに呼ぶと、0 時をまたいだときに、取れたばかりの分が「先の日付」に見えるため）
     *
     * @return list<string>|null
     */
    public function files(): ?array
    {
        // file_exists は、つなぎ先が消えたリンクでも「ない」と答える。リンクそのものがあるかは lstat で見る（あるのに読めないときは null）
        if (@lstat($this->directory) === false) {
            return [];
        }
        $names = @scandir($this->directory);

        // 「.」「..」は、フォルダ自身と 1 つ上を表す印で、中身ではない
        return $names === false ? null : array_values(array_diff($names, ['.', '..']));
    }

    /**
     * お知らせの文。A（最後に取れた日）と B（先の日付）を別々に決めて、当てはまるものを全部返す
     *
     * @param  list<string>|null  $files  files() の結果
     * @return list<array{text: string, hint: string|null}>
     */
    public function alerts(?array $files, CarbonImmutable $today): array
    {
        $dates = [];
        $hasFuture = false;
        foreach ($files ?? [] as $name) {
            $date = $this->autoBackupDate($name, $today);
            if ($date === null) {
                continue;
            }
            if ($date->greaterThan($today)) {
                $hasFuture = true;
            } else {
                $dates[$name] = $date;
            }
        }

        $alerts = [];
        $text = $files === null ? $this->unknownText() : $this->lastBackupText($dates, $today);
        if ($text !== null) {
            $alerts[] = ['text' => $text, 'hint' => self::HINT];
        }
        if ($hasFuture) {
            $alerts[] = ['text' => '先の日付の自動バックアップがあります。PC の時計と地域の設定を確かめて、'.self::README.'のとおりに直してください。', 'hint' => null];
        }

        return $alerts;
    }

    /**
     * A の文。知らせることがなければ null
     *
     * @param  array<string, CarbonImmutable>  $dates  今日までの自動の分：名前 → 日付
     */
    private function lastBackupText(array $dates, CarbonImmutable $today): ?string
    {
        if ($dates === []) {
            return '今日までの自動バックアップがありません。';
        }

        // 名前は年月日・時分秒の順なので、名前の大きい順＝新しい順（大文字の名前があっても順番が変わらないように、そろえて比べる）
        uksort($dates, fn (string $a, string $b) => strcmp(strtolower($b), strtolower($a)));
        $skippedUnreadable = false;
        foreach ($dates as $name => $date) {
            $complete = $this->isComplete($name);
            if ($complete === null) {
                $skippedUnreadable = true;
            }
            if ($complete !== true) {
                continue;
            }

            // 最後まで書けている、いちばん新しい分が見つかった。12 時に取る前の朝は昨日の分が最新なので、昨日までは知らせない
            $days = (int) $date->diffInDays($today);
            if ($days <= 1) {
                return null;
            }
            // それより新しい分に開けないものがあるときは、取れているかもしれないので「取れていない」と言い切らない
            if ($skippedUnreadable) {
                return $this->unknownText();
            }
            $day = $date->locale('ja')->isoFormat($date->year === $today->year ? 'M月D日（ddd）' : 'YYYY年M月D日（ddd）');

            return "自動バックアップが取れていません。最後に取れたのは {$day}（{$days} 日前）です。";
        }

        return $this->unknownText();
    }

    private function unknownText(): string
    {
        return '自動バックアップが取れているか、確かめられませんでした。';
    }

    /** 自動バックアップのファイルなら、名前の日付。ちがう名前・本当にない日付・フォルダなら null */
    private function autoBackupDate(string $name, CarbonImmutable $today): ?CarbonImmutable
    {
        if (preg_match('/^kakeibo-(\d{4})(\d{2})(\d{2})-\d{6}-auto\.sql\z/i', $name, $m) !== 1
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            // is_file で「ファイルだけ」にすると、一覧を読んだあとに消えた分が、黙って「なかった」ことになる
            || is_dir($this->path($name))) {
            return null;
        }

        // 「今日」と同じ時刻のまま日付だけを替える（引き算すると、ちょうど日数になる）
        return $today->setDate((int) $m[1], (int) $m[2], (int) $m[3]);
    }

    /**
     * 最後まで書けているか。開けない・読めないときは null。
     * 決まりは scripts/db-backup-common.ps1 の Test-DumpComplete と同じ（終わりの 3 行のどれかが「-- Dump completed」で始まる）
     */
    private function isComplete(string $name): ?bool
    {
        $handle = @fopen($this->path($name), 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            $stat = @fstat($handle);
            if ($stat === false) {
                return null;
            }
            $size = $stat['size'];
            $from = max(0, $size - self::TAIL_BYTES);
            $tail = @fseek($handle, $from) === 0 ? @stream_get_contents($handle, self::TAIL_BYTES) : false;
        } finally {
            fclose($handle);
        }
        // 大きさがあるのに 1 文字も読めないのは、中身がないのではなく、読むのに失敗している（ほかのプログラムが押さえているとき）
        if ($tail === false || ($tail === '' && $size > 0)) {
            return null;
        }

        // 途中から読んだときの最初の行は、行の切れ端かもしれないので使わない（行の途中の文字を、行の始まりと見まちがえないため）
        if ($from > 0) {
            $newline = strpos($tail, "\n");
            if ($newline === false) {
                return false;
            }
            $tail = substr($tail, $newline + 1);
        }

        // 最後の改行のあとは行と数えない（PowerShell の Get-Content -Tail と同じ数え方）
        $lines = explode("\n", (string) preg_replace('/\r?\n\z/', '', $tail));
        foreach (array_slice($lines, -3) as $line) {
            if (stripos($line, '-- Dump completed') === 0) {
                return true;
            }
        }

        return false;
    }

    private function path(string $name): string
    {
        return $this->directory.DIRECTORY_SEPARATOR.$name;
    }
}
