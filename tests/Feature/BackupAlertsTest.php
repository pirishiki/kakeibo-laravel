<?php

namespace Tests\Feature;

use App\Support\BackupFolder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;

/**
 * ホームの自動バックアップのお知らせ：フォルダを調べて文を決める部品（画面設計書 5.2「自動バックアップのお知らせ」）
 * 画面を通す確かめは BackupAlertsScreenTest.php。今日は 2026年12月24日（木）
 * 本物の backups フォルダは使わない（毎回、一時フォルダを作って消す）
 */
class BackupAlertsTest extends TestCase
{
    private const HINT = 'PC を起動した直後なら、数分後に開き直してください。消えないときは、README の「8. データベースのバックアップと、元に戻す」を見てください。';

    private const UNKNOWN = '自動バックアップが取れているか、確かめられませんでした。';

    private const NONE = '今日までの自動バックアップがありません。';

    private const FUTURE = '先の日付の自動バックアップがあります。PC の時計と地域の設定を確かめて、README の「8. データベースのバックアップと、元に戻す」のとおりに直してください。';

    private const DONE = "-- MySQL dump\nINSERT INTO t VALUES (1);\n\n-- Dump completed on 2026-12-24 12:00:00\n";

    private const CUT = "-- MySQL dump\nINSERT INTO t VALUES (1);\n";

    private string $root;

    private string $dir;

    /** @var list<resource> 独り占めの鍵をかけたままのファイル */
    private array $locks = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::create(2026, 12, 24, 12));
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'kakeibo-backup-test-'.bin2hex(random_bytes(8));
        $this->dir = $this->root.DIRECTORY_SEPARATOR.'backups';
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->locks as $handle) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        $this->locks = [];
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date);
    }

    private function fileName(string $date, string $time = '120000'): string
    {
        return 'kakeibo-'.str_replace('-', '', $date).'-'.$time.'-auto.sql';
    }

    private function write(string $name, string $content = self::DONE): string
    {
        file_put_contents($this->dir.DIRECTORY_SEPARATOR.$name, $content);

        return $name;
    }

    /** A1 の文。日付の形は画面設計書 4 章の 5（今年でないときだけ年をつける） */
    private function a1(string $date, string $today): string
    {
        $d = $this->day($date);
        $t = $this->day($today);
        $label = ($d->year === $t->year ? '' : $d->year.'年').$d->month.'月'.$d->day.'日（'.['日', '月', '火', '水', '木', '金', '土'][$d->dayOfWeek].'）';

        return '自動バックアップが取れていません。最後に取れたのは '.$label.'（'.(int) round($d->diffInDays($t)).' 日前）です。';
    }

    /**
     * 出る文（A が先、B が後）と、添え書き（A だけにつく）を丸ごと比べる
     *
     * @param  list<string>  $texts
     * @param  list<array{text: string, hint: string|null}>  $actual
     */
    private function assertTexts(array $texts, array $actual, string $message = ''): void
    {
        $expected = array_map(fn (string $text) => ['text' => $text, 'hint' => $text === self::FUTURE ? null : self::HINT], $texts);
        $normalized = array_map(fn (array $row) => ['text' => $row['text'], 'hint' => $row['hint']], $actual);
        $this->assertSame($expected, $normalized, $message);
    }

    /**
     * ホームと同じ順で呼ぶ：一覧を読んでから、文を決める
     *
     * @return list<array{text: string, hint: string|null}>
     */
    private function alerts(string $today = '2026-12-24', ?string $directory = null): array
    {
        $this->travelTo($this->day($today)->setTime(12, 0));
        $folder = new BackupFolder($directory ?? $this->dir);

        return $folder->alerts($folder->files(), $this->day($today));
    }

    // ---- files() ----

    public function test_files_直下の名前の一覧を返し_中のフォルダの中身は入れない(): void
    {
        $this->write($this->fileName('2026-12-24'));
        $this->write('memo.txt', 'x');
        mkdir($this->dir.'/broken');
        $this->write('broken/'.$this->fileName('2026-12-23'));

        $files = (new BackupFolder($this->dir))->files();

        $this->assertNotNull($files);
        $this->assertContains($this->fileName('2026-12-24'), $files);
        $this->assertContains('memo.txt', $files);
        $this->assertNotContains($this->fileName('2026-12-23'), $files);
        $this->assertNotContains('.', $files);
        $this->assertNotContains('..', $files);
        $this->assertTrue(array_is_list($files));
    }

    public function test_files_フォルダがなければ空の一覧(): void
    {
        $this->assertSame([], (new BackupFolder($this->root.'/ない'))->files());
    }

    public function test_b14_files_フォルダではなくファイルなら_null_で_a3(): void
    {
        $path = $this->root.'/file';
        file_put_contents($path, 'x');
        $folder = new BackupFolder($path);

        $this->assertNull($folder->files());
        $this->assertTexts([self::UNKNOWN], $folder->alerts($folder->files(), $this->day('2026-12-24')));
    }

    public function test_s7_一覧が_null_なら_a3(): void
    {
        $this->assertTexts([self::UNKNOWN], (new BackupFolder($this->dir))->alerts(null, $this->day('2026-12-24')));
    }

    // ---- 境目・量 B1〜B13 ----

    public function test_b1_候補0件は_a2(): void
    {
        $this->assertTexts([self::NONE], $this->alerts());
    }

    public function test_b2_候補1件_今日_は何も出ない(): void
    {
        $this->write($this->fileName('2026-12-24'));

        $this->assertTexts([], $this->alerts());
    }

    public function test_c10_昨日は出さず_2日前は出す(): void
    {
        $this->write($this->fileName('2026-12-23', '000000'));
        $this->assertTexts([], $this->alerts());
        $this->assertTexts([$this->a1('2026-12-23', '2026-12-25')], $this->alerts('2026-12-25'));
    }

    public function test_a1の文は設計書の例と同じ(): void
    {
        $this->write($this->fileName('2026-12-21'));

        $this->assertTexts(['自動バックアップが取れていません。最後に取れたのは 12月21日（月）（3 日前）です。'], $this->alerts());
    }

    public function test_b3_候補1000件で全部切れていると_a3(): void
    {
        $date = $this->day('2026-12-24');
        for ($i = 0; $i < 1000; $i++) {
            $this->write($this->fileName($date->subDays($i)->toDateString()), self::CUT);
        }

        $this->assertTexts([self::UNKNOWN], $this->alerts());
    }

    /**
     * 中身ごとの「最後まで書けている」の判定。取れた日は 3 日前にする（数えれば A1、数えなければ A3）
     *
     * @return array<string, array{string, bool}>
     */
    public static function contents(): array
    {
        $line = '-- Dump completed on 2026-12-21 12:00:00';
        // 終わりの 4096 バイトが、ちょうど行の途中の「-- Dump completed」から始まるファイル
        $middle = "-- MySQL dump\nINSERT 'aaa".str_pad($line."\n", 4096, 'z');
        // 本当の終わりの行のあとに、とても長い行がある（終わりの 4KB より前になる）
        $far = "x\n".$line."\n".str_repeat('y', 5000)."\n";

        return [
            'B4 空のファイル' => ['', false],
            'B5 終わりの行のあとに空行2つ' => ["a\n".$line."\n\n\n", true],
            'B6 終わりの行のあとに空行3つ' => ["a\n".$line."\n\n\n\n", false],
            '最後の3行の3つ目' => ["a\n".$line."\nb\nc\n", true],
            '最後から4行目' => ["a\n".$line."\nb\nc\nd\n", false],
            'CRLF' => ["a\r\n".$line."\r\n\r\n", true],
            '終わりの改行なし' => ["a\n".$line, true],
            '1行だけ' => [$line, true],
            '大文字' => ["a\n-- DUMP COMPLETED ON 2026\n", true],
            '小文字' => ["a\n-- dump completed\n", true],
            'B7 行の途中' => ["a\nINSERT '-- Dump completed';\n", false],
            'B7 行の頭に空白' => ["a\n  ".$line."\n", false],
            'B7 4KBの切れ目がちょうど行の途中の前' => [$middle, false],
            'B7 長い1行の途中で4KBより短い終わり' => [str_repeat('q', 6000).$line."\n", false],
            'B8 とても大きいファイル' => [str_repeat("INSERT INTO t VALUES (1);\n", 50000).$line."\n", true],
            'ちょうど4096バイトで1行目が終わりの行' => [str_pad($line."\n", 4095, 'z')."\n", true],
            '4097バイトで終わりの行は2行目' => [str_pad("a\n".$line."\n", 4096, 'z')."\n", true],
            '終わりの4KBより前の行は読まない' => [$far, false],
        ];
    }

    #[DataProvider('contents')]
    public function test_b4から_b8_終わりの行の数え方(string $content, bool $complete): void
    {
        $this->write($this->fileName('2026-12-21'), $content);

        $this->assertTexts([$complete ? $this->a1('2026-12-21', '2026-12-24') : self::UNKNOWN], $this->alerts());
    }

    /**
     * 名前ごとの「自動の分」の判定。null は候補にしない（A2）、文字はその名前の日付
     *
     * @return array<string, array{string, string|null}>
     */
    public static function names(): array
    {
        return [
            'B9 本当にない日付' => ['kakeibo-20261399-120000-auto.sql', null],
            'B9 2月30日' => ['kakeibo-20260230-120000-auto.sql', null],
            'B9 うるう年でない2月29日' => ['kakeibo-20260229-120000-auto.sql', null],
            'B10 大文字の終わり' => ['kakeibo-20261221-120000-AUTO.SQL', '2026-12-21'],
            'B10 大文字の頭' => ['KAKEIBO-20261221-120000-auto.sql', '2026-12-21'],
            'B11 戻す前' => ['kakeibo_restore-20261224-120000-before-restore.sql', null],
            'B11 戻す前（同じ DB 名）' => ['kakeibo-20261224-120000-before-restore.sql', null],
            'B11 テスト' => ['kakeibo-20261224-120000-test.sql', null],
            'B11 手で取った' => ['kakeibo-20261224-120000.sql', null],
            'B11 書いている途中' => ['kakeibo-20261224-120000-auto.sql.partial', null],
            'ほかの DB の自動' => ['kakeibo_restore-20261224-120000-auto.sql', null],
            '前に文字がある' => ['old-kakeibo-20261224-120000-auto.sql', null],
            '時分秒がない' => ['kakeibo-20261224-auto.sql', null],
            '先の日付でも手で取ったものはBにしない' => ['kakeibo-20270101-120000.sql', null],
            '先の日付でも書いている途中はBにしない' => ['kakeibo-20270101-120000-auto.sql.partial', null],
        ];
    }

    #[DataProvider('names')]
    public function test_b9から_b11_名前の決まり(string $name, ?string $date): void
    {
        $this->write($name);

        $this->assertTexts([$date === null ? self::NONE : $this->a1($date, '2026-12-24')], $this->alerts());
    }

    public function test_b12_候補と同じ名前のフォルダは候補にしない(): void
    {
        mkdir($this->dir.'/'.$this->fileName('2026-12-24'));
        mkdir($this->dir.'/'.$this->fileName('2027-01-10'));

        $this->assertTexts([self::NONE], $this->alerts());
    }

    public function test_b13_同じ日の新しいほうが切れていたら_もう1つを数える(): void
    {
        $this->write($this->fileName('2026-12-23', '120000'));
        $this->write($this->fileName('2026-12-23', '180000'), self::CUT);

        $this->assertTexts([], $this->alerts());
    }

    public function test_k3_日付は名前から読み_更新日時は使わない(): void
    {
        $name = $this->write($this->fileName('2026-12-21'));
        touch($this->dir.'/'.$name, $this->day('2026-12-24 11:00')->getTimestamp());

        $this->assertTexts([$this->a1('2026-12-21', '2026-12-24')], $this->alerts());
    }

    public function test_一覧の順番によらず_いちばん新しい日を選ぶ(): void
    {
        $names = [$this->write($this->fileName('2026-12-10')), $this->write($this->fileName('2026-12-20')), $this->write($this->fileName('2026-12-15'))];
        $folder = new BackupFolder($this->dir);

        foreach ([$names, array_reverse($names)] as $files) {
            $this->assertTexts([$this->a1('2026-12-20', '2026-12-24')], $folder->alerts($files, $this->day('2026-12-24')));
        }
    }

    // ---- 開けない・読めない ----

    public function test_一覧にあって消えた名前は開けないと数え_エラーにしない(): void
    {
        $folder = new BackupFolder($this->dir);
        $old = $this->write($this->fileName('2026-12-21'));
        $gone = $this->fileName('2026-12-24');

        $this->assertTexts([self::UNKNOWN], $folder->alerts([$old, $gone], $this->day('2026-12-24')));
    }

    public function test_本物のホームは_リポジトリの_backups_フォルダを見る(): void
    {
        $this->assertEquals(new BackupFolder(base_path('backups')), app(BackupFolder::class));
    }

    public function test_つなぎ先が消えたリンクは_ないのではなく読めないと数える(): void
    {
        $link = $this->root.DIRECTORY_SEPARATOR.'link';
        // Windows では、リンクを作る権利がない PC がある（CI の Linux ではいつも作れる）
        if (! @symlink($this->root.DIRECTORY_SEPARATOR.'nowhere', $link)) {
            $this->markTestSkipped('この PC ではリンクを作れない');
        }

        $this->assertNull((new BackupFolder($link))->files());
    }

    public function test_大文字と小文字の名前がまざっていても_新しい順に調べる(): void
    {
        $this->write(strtoupper($this->fileName('2026-12-24')));
        $this->write($this->fileName('2026-12-21'));

        $this->assertTexts([], $this->alerts());
    }

    public function test_今日に時刻がついていても_日付だけで数える(): void
    {
        $this->write($this->fileName('2026-12-22'));
        $folder = new BackupFolder($this->dir);

        $this->assertTexts([$this->a1('2026-12-22', '2026-12-24')], $folder->alerts($folder->files(), $this->day('2026-12-24')->setTime(18, 30)));
    }

    public function test_大きさはあるのに中身を読めないファイルは_切れているのではなく開けないと数える(): void
    {
        // 開けて大きさもわかるのに、読むと失敗するファイル（OS によらず同じ形を作るため、にせの置き場を使う）
        $wrapper = new class
        {
            /** @var resource|null */
            public $context;

            public function stream_open(): bool
            {
                return true;
            }

            /** @return array{size: int} */
            public function stream_stat(): array
            {
                return ['size' => 100];
            }

            public function stream_seek(): bool
            {
                return true;
            }

            public function stream_tell(): int
            {
                return 0;
            }

            public function stream_read(): false
            {
                return false;
            }

            public function stream_eof(): bool
            {
                return true;
            }

            /** フォルダかどうかを聞かれたら、ちがうと答える */
            public function url_stat(): false
            {
                return false;
            }
        };
        stream_wrapper_register('kakeibo-unreadable', $wrapper::class);
        try {
            $folder = new BackupFolder('kakeibo-unreadable://backups');
            $method = new \ReflectionMethod($folder, 'isComplete');

            $this->assertNull($method->invoke($folder, $this->fileName('2026-12-24')));
        } finally {
            stream_wrapper_unregister('kakeibo-unreadable');
        }
    }

    public function test_1つだけの分が一覧を読んだあとに消えたら_ないと言い切らず_a3(): void
    {
        $this->assertTexts([self::UNKNOWN], (new BackupFolder($this->dir))->alerts([$this->fileName('2026-12-24')], $this->day('2026-12-24')));
    }

    public function test_同じ日の_あとの時刻の分が開けないときも_a3(): void
    {
        $this->write($this->fileName('2026-12-21', '120000'));
        $files = [$this->fileName('2026-12-21', '120000'), $this->fileName('2026-12-21', '130000')];

        $this->assertTexts([self::UNKNOWN], (new BackupFolder($this->dir))->alerts($files, $this->day('2026-12-24')));
    }

    public function test_名前の時刻が本当になくても_スクリプトと同じく数える(): void
    {
        $this->write($this->fileName('2026-12-24', '999999'));

        $this->assertTexts([], $this->alerts());
    }

    public function test_新しい分が開けなくても_昨日の分があれば何も出ない(): void
    {
        $folder = new BackupFolder($this->dir);
        $yesterday = $this->write($this->fileName('2026-12-23'));

        $this->assertTexts([], $folder->alerts([$yesterday, $this->fileName('2026-12-24')], $this->day('2026-12-24')));
    }

    public function test_取れた日より古い分が開けなくても_a1のまま(): void
    {
        $folder = new BackupFolder($this->dir);
        $counted = $this->write($this->fileName('2026-12-21'));

        $this->assertTexts([$this->a1('2026-12-21', '2026-12-24')], $folder->alerts([$this->fileName('2026-12-20'), $counted], $this->day('2026-12-24')));
    }

    public function test_先の日付の分は開けなくても_aに数えず_bだけ足す(): void
    {
        $folder = new BackupFolder($this->dir);
        $old = $this->write($this->fileName('2026-12-21'));

        $this->assertTexts(
            [$this->a1('2026-12-21', '2026-12-24'), self::FUTURE],
            $folder->alerts([$old, $this->fileName('2027-01-03')], $this->day('2026-12-24')),
        );
    }

    /** Windows では、独り占めの鍵がかかったファイルは、開けても読むのに失敗する */
    private function lock(string $name): mixed
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('読むのに失敗させる鍵は Windows だけで効く');
        }
        $handle = fopen($this->dir.'/'.$name, 'r+');
        $this->assertTrue(flock($handle, LOCK_EX));
        $this->locks[] = $handle;

        return $handle;
    }

    public function test_t8_読めないファイルは_a3_読めるようになると本当の日付になる(): void
    {
        $this->write($this->fileName('2026-12-21'));
        $latest = $this->write($this->fileName('2026-12-24'));
        $handle = $this->lock($latest);

        $this->assertTexts([self::UNKNOWN], $this->alerts());

        flock($handle, LOCK_UN);
        $this->assertTexts([], $this->alerts());
    }

    // ---- 先の日付 B ----

    public function test_b_明日の分があると_bが出て_切れていても_bが出る(): void
    {
        $this->write($this->fileName('2026-12-24'));
        $this->write($this->fileName('2026-12-25'), self::CUT);

        $this->assertTexts([self::FUTURE], $this->alerts());
    }

    public function test_b_先の日付がいくつあっても1回だけ(): void
    {
        $this->write($this->fileName('2027-01-01'));
        $this->write($this->fileName('2027-02-01'));

        $this->assertTexts([self::NONE, self::FUTURE], $this->alerts());
    }

    // ---- 時間 G ----

    public function test_g4_月をまたぐ(): void
    {
        $this->write($this->fileName('2026-11-30'));

        $this->assertTexts([$this->a1('2026-11-30', '2026-12-02')], $this->alerts('2026-12-02'));
    }

    public function test_g5_年をまたいでも昨日なら何も出ない(): void
    {
        $this->write($this->fileName('2026-12-31'));

        $this->assertTexts([], $this->alerts('2027-01-01'));
    }

    public function test_今年でない日付には年がつく(): void
    {
        $this->write($this->fileName('2026-12-31'));

        $this->assertTexts(['自動バックアップが取れていません。最後に取れたのは 2026年12月31日（木）（3 日前）です。'], $this->alerts('2027-01-03'));
    }

    public function test_1年より前は日数もそのまま(): void
    {
        $this->write($this->fileName('2025-12-24'));

        $this->assertTexts(['自動バックアップが取れていません。最後に取れたのは 2025年12月24日（水）（365 日前）です。'], $this->alerts());
    }

    public function test_g6_うるう日を数える(): void
    {
        $this->write($this->fileName('2028-02-28'));

        $this->assertTexts(['自動バックアップが取れていません。最後に取れたのは 2月28日（月）（2 日前）です。'], $this->alerts('2028-03-01'));
    }

    public function test_g6_うるう日の名前は候補になる(): void
    {
        $this->write($this->fileName('2028-02-29'));

        $this->assertTexts([], $this->alerts('2028-03-01'));
    }

    public function test_g7_時計が先へ進んで取った分は_bで_aは今日までの分で決める(): void
    {
        $this->write($this->fileName('2026-12-20'));
        $this->write($this->fileName('2027-12-24'));

        $this->assertTexts([$this->a1('2026-12-20', '2026-12-24'), self::FUTURE], $this->alerts());
    }

    public function test_g8_時計が後ろへずれていると_b_直すと消える(): void
    {
        $this->write($this->fileName('2026-12-24'));

        // 時計が 10 日前：今日の分が先の日付に見える
        $this->assertTexts([self::NONE, self::FUTURE], $this->alerts('2026-12-14'));
        $this->assertTexts([], $this->alerts('2026-12-24'));
    }

    public function test_g9_名前の日付が1日遅れると_1日早く_a1が出る(): void
    {
        // 本当は昨日の朝に取ったが、名前はおととい
        $this->write($this->fileName('2026-12-22'));

        $this->assertTexts([$this->a1('2026-12-22', '2026-12-24')], $this->alerts());
    }

    public function test_g10_名前の日付が明日だと_b_日が変わると消える(): void
    {
        $this->write($this->fileName('2026-12-24'));
        $this->write($this->fileName('2026-12-25', '000500'));

        $this->assertTexts([self::FUTURE], $this->alerts('2026-12-24'));
        $this->assertTexts([], $this->alerts('2026-12-25'));
    }

    // ---- 読むだけ（K12・C1・C2・C6） ----

    public function test_読むだけで_何も書かず何度呼んでも同じ(): void
    {
        $this->write($this->fileName('2026-12-20'));
        $this->write($this->fileName('2026-12-22'), self::CUT);
        $this->write($this->fileName('2027-01-01'), '');
        $this->write('restore-in-progress-kakeibo.txt', 'x');
        $snapshot = function (): array {
            clearstatcache();
            $all = [];
            foreach (File::allFiles($this->dir) as $file) {
                $all[$file->getRelativePathname()] = [md5_file($file->getPathname()), $file->getMTime()];
            }
            ksort($all);

            return $all;
        };
        $before = $snapshot();

        $first = $this->alerts();
        $second = $this->alerts();

        $this->assertSame($first, $second);
        $this->assertSame($before, $snapshot());
    }

    // ---- 段 5：続けて起きる順番 ----

    public function test_t1_金曜に取り_月曜にすぐ開くと_a1_取れたら消える(): void
    {
        $this->write($this->fileName('2026-12-18'));

        $this->assertTexts(['自動バックアップが取れていません。最後に取れたのは 12月18日（金）（3 日前）です。'], $this->alerts('2026-12-21'));
        $this->write($this->fileName('2026-12-21'));
        $this->assertTexts([], $this->alerts('2026-12-21'));
    }

    public function test_t2_タスクが消えると_3日目から出続ける(): void
    {
        $this->write($this->fileName('2026-12-24'));

        $this->assertTexts([], $this->alerts('2026-12-24'));
        $this->assertTexts([], $this->alerts('2026-12-25'));
        foreach (['2026-12-26', '2026-12-27', '2027-01-05'] as $today) {
            $this->assertTexts([$this->a1('2026-12-24', $today)], $this->alerts($today), $today);
        }
    }

    public function test_t3_最新が切れる_移すのと重なる_取り直す(): void
    {
        $this->write($this->fileName('2026-12-21'));
        $cut = $this->write($this->fileName('2026-12-24', '120000'), self::CUT);

        $this->assertTexts([$this->a1('2026-12-21', '2026-12-24')], $this->alerts());

        // 一覧を読んだあとで broken へ移る
        $folder = new BackupFolder($this->dir);
        $files = $folder->files();
        mkdir($this->dir.'/broken');
        rename($this->dir.'/'.$cut, $this->dir.'/broken/'.$cut);
        $this->assertTexts([self::UNKNOWN], $folder->alerts($files, $this->day('2026-12-24')));

        $this->write($this->fileName('2026-12-24', '120500'));
        $this->assertTexts([], $this->alerts());
    }

    public function test_t4_時計が1年先へ_直す_タスクが止まる_ファイルを移す(): void
    {
        $this->write($this->fileName('2026-12-24'));
        $future = $this->write($this->fileName('2027-12-24'));

        $this->assertTexts([self::FUTURE], $this->alerts('2026-12-24'));
        $this->assertTexts([self::FUTURE], $this->alerts('2026-12-25'));
        $this->assertTexts([$this->a1('2026-12-24', '2026-12-26'), self::FUTURE], $this->alerts('2026-12-26'));
        unlink($this->dir.'/'.$future);
        $this->assertTexts([$this->a1('2026-12-24', '2026-12-26')], $this->alerts('2026-12-26'));
    }

    public function test_t5_時計が10日先で取った分は_設計書の決定どおりに見える(): void
    {
        // 12-24 が「0 日目」のふつうの分。時計が 10 日先のあいだに取った分は 2027-01-03
        $this->write($this->fileName('2026-12-24'));
        $this->write($this->fileName('2027-01-03'));

        for ($i = 0; $i <= 14; $i++) {
            $today = $this->day('2026-12-24')->addDays($i)->toDateString();
            $expected = match (true) {
                $i <= 1 => [self::FUTURE],
                $i <= 9 => [$this->a1('2026-12-24', $today), self::FUTURE],
                $i <= 11 => [],
                default => [$this->a1('2027-01-03', $today)],
            };
            $this->assertTexts($expected, $this->alerts($today), $i.' 日目');
        }
    }

    /**
     * @return array<string, array{int}>
     */
    public static function seeds(): array
    {
        return ['種 1' => [1], '種 2' => [2], '種 3' => [3], '種 107' => [107], '種 2026' => [2026], '種 4096' => [4096]];
    }

    /**
     * 順番を混ぜる確かめ：毎日でたらめに出来事を起こし、不変条件 I1・I2・I5 と B を毎回確かめる。
     * 部品とは別の数え方（手元の「日付 → 状態」の控えから数える）にする。1 つの日付のファイルは 1 つだけ
     */
    #[DataProvider('seeds')]
    public function test_出来事を混ぜても不変条件が守られる(int $seed): void
    {
        $random = new Randomizer(new Mt19937($seed));
        $folder = new BackupFolder($this->dir);
        /** @var array<string, string> $model 日付 → ok（数えられる）／cut（切れている）／gone（一覧にだけある＝開けない） */
        $model = [];
        $start = $this->day('2026-12-01');

        for ($i = 0; $i < 120; $i++) {
            $today = $start->addDays($i);
            $this->travelTo($today->setTime(12, 0));
            $set = function (string $date, string $state) use (&$model): void {
                $model[$date] = $state;
                $path = $this->dir.'/'.$this->fileName($date);
                if ($state === 'gone') {
                    File::delete($path);
                } else {
                    file_put_contents($path, $state === 'ok' ? self::DONE : self::CUT);
                }
            };

            // 出来事
            switch ($random->getInt(0, 9)) {
                case 0:
                case 1:
                case 2:
                    $set($today->toDateString(), 'ok');
                    break;
                case 3:
                    $set($today->toDateString(), 'cut');
                    break;
                case 4:
                    $set($today->toDateString(), 'gone');
                    break;
                case 5:
                    $this->write('kakeibo-'.$today->format('Ymd').'-130000.sql');
                    break;
                case 6:
                    $set($today->addDays($random->getInt(1, 15))->toDateString(), ['ok', 'cut', 'gone'][$random->getInt(0, 2)]);
                    break;
                case 7:
                    // ファイルを消す（先の日付を移す・整理）
                    if ($model !== []) {
                        $keys = array_keys($model);
                        $date = $keys[$random->getInt(0, count($keys) - 1)];
                        File::delete($this->dir.'/'.$this->fileName($date));
                        unset($model[$date]);
                    }
                    break;
                default:
                    break; // 何も起きない日
            }

            $files = $folder->files();
            foreach ($model as $date => $state) {
                if ($state === 'gone') {
                    $files[] = $this->fileName($date);
                }
            }
            $actual = $folder->alerts($files, $today);

            // 控えから数える
            $now = $today->toDateString();
            $yesterday = $today->subDay()->toDateString();
            $hasFuture = false;
            $hasPast = false;
            $lastOk = null;
            $lastGone = null;
            foreach ($model as $date => $state) {
                if ($date > $now) {
                    $hasFuture = true;

                    continue;
                }
                $hasPast = true;
                if ($state === 'ok' && ($lastOk === null || $date > $lastOk)) {
                    $lastOk = $date;
                }
                if ($state === 'gone' && ($lastGone === null || $date > $lastGone)) {
                    $lastGone = $date;
                }
            }
            $recent = $lastOk !== null && $lastOk >= $yesterday;

            $expected = [];
            if (! $recent) {
                $expected[] = match (true) {
                    ! $hasPast => self::NONE,
                    $lastOk !== null && ($lastGone === null || $lastGone < $lastOk) => $this->a1($lastOk, $now),
                    default => self::UNKNOWN,
                };
            }
            if ($hasFuture) {
                $expected[] = self::FUTURE;
            }
            $this->assertTexts($expected, $actual, '種 '.$seed.'、'.$now.'、'.json_encode($model));
        }
    }
}
