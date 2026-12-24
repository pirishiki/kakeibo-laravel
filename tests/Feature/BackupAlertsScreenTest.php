<?php

namespace Tests\Feature;

use App\Livewire\PendingAmounts;
use App\Models\Account;
use App\Models\Recurring;
use App\Models\User;
use App\Support\BackupFolder;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * ホームの自動バックアップのお知らせ：画面を通す確かめ（画面設計書 5.2）。状態 × 出来事の表は、1 マス 1 本
 * 今日は 2026年12月24日（木）。本物の backups フォルダは使わない
 *
 * マスの書き方：''＝何も出ない、'A1:2'＝A1（開いた日の 2 日前に取れた）、'A2'、'A3'、'B'（空白でつなぐと両方）
 */
class BackupAlertsScreenTest extends TestCase
{
    use RefreshDatabase;

    private const HINT = 'PC を起動した直後なら、数分後に開き直してください。消えないときは、README の「8. データベースのバックアップと、元に戻す」を見てください。';

    private const UNKNOWN = '自動バックアップが取れているか、確かめられませんでした。';

    private const NONE = '今日までの自動バックアップがありません。';

    private const FUTURE = '先の日付の自動バックアップがあります。PC の時計と地域の設定を確かめて、README の「8. データベースのバックアップと、元に戻す」のとおりに直してください。';

    private const DONE = "-- MySQL dump\n\n-- Dump completed on 2026-12-24 12:00:00\n";

    private const CUT = "-- MySQL dump\nINSERT INTO t VALUES (1);\n";

    private const TODAY = '2026-12-24';

    private string $root;

    private string $dir;

    /** @var list<string> 一覧にだけ足す名前（＝開けないファイル） */
    private array $ghosts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 12:00'));
        $this->actingAs(User::factory()->create());
        Account::factory()->create(['name' => '財布', 'initial_balance' => 10000]);
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'kakeibo-backup-screen-'.bin2hex(random_bytes(8));
        $this->dir = $this->root.DIRECTORY_SEPARATOR.'backups';
        mkdir($this->dir, 0777, true);
        $this->ghosts = [];
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    // ---- 準備 ----

    private function dayAt(int $offset): CarbonImmutable
    {
        return CarbonImmutable::parse(self::TODAY)->addDays($offset);
    }

    private function fileName(int $offset, string $time = '120000'): string
    {
        return 'kakeibo-'.$this->dayAt($offset)->format('Ymd').'-'.$time.'-auto.sql';
    }

    private function write(string $name, string $content = self::DONE): void
    {
        file_put_contents($this->dir.'/'.$name, $content);
    }

    private function auto(int $offset, string $kind = 'ok', string $time = '120000'): void
    {
        if ($kind === 'gone') {
            $this->ghosts[] = $this->fileName($offset, $time);

            return;
        }
        $this->write($this->fileName($offset, $time), $kind === 'ok' ? self::DONE : self::CUT);
    }

    /**
     * 調べるフォルダ。$vanish は、一覧を読んだ直後に消すファイルの名前（'' なら消さない）
     */
    private function folder(?string $directory = null, string $vanish = ''): BackupFolder
    {
        return new class($directory ?? $this->dir, $this->ghosts, $vanish) extends BackupFolder
        {
            /** @param  list<string>  $ghosts */
            public function __construct(private string $path, private array $ghosts, private string $vanish)
            {
                parent::__construct($path);
            }

            public function files(): ?array
            {
                $files = parent::files();
                if ($files === null) {
                    return null;
                }
                if ($this->vanish !== '' && is_file($this->path.'/'.$this->vanish)) {
                    unlink($this->path.'/'.$this->vanish);
                }

                return [...$files, ...$this->ghosts];
            }
        };
    }

    /** 一覧を読めないフォルダ */
    private function unreadable(): BackupFolder
    {
        return new class($this->dir) extends BackupFolder
        {
            public function files(): ?array
            {
                return null;
            }
        };
    }

    private function bind(BackupFolder $folder): void
    {
        $this->app->instance(BackupFolder::class, $folder);
    }

    /** 手元（local）でホームを開く。POST は local だと CSRF で落ちるので、GET のあいだだけ切りかえる */
    private function home(?string $url = null): string
    {
        $this->app['env'] = 'local';
        try {
            return (string) $this->get($url ?? '/')->assertOk()->getContent();
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    /** @return list<array{text: string, hint: string|null}> */
    private function alertsNow(BackupFolder $folder): array
    {
        return $folder->alerts($folder->files(), CarbonImmutable::today());
    }

    private function pending(?BackupFolder $folder = null): Testable
    {
        return Livewire::test(PendingAmounts::class, ['backupAlerts' => $this->alertsNow($folder ?? $this->folder())]);
    }

    // ---- 確かめ ----

    /** Livewire が持つ値の控え（wire:snapshot）に入った文を、画面に出た文と数えないように取りのぞく */
    private function visible(string $html): string
    {
        return (string) preg_replace('/\swire:(snapshot|effects)="[^"]*"/', '', $html);
    }

    /** @return list<string> */
    private function texts(string $code, int $openDay = 0): array
    {
        $texts = [];
        foreach ($code === '' ? [] : explode(' ', $code) as $part) {
            if (str_starts_with($part, 'A1:')) {
                $days = (int) substr($part, 3);
                $d = $this->dayAt($openDay - $days);
                $year = $d->year === $this->dayAt($openDay)->year ? '' : $d->year.'年';
                $weekday = ['日', '月', '火', '水', '木', '金', '土'][$d->dayOfWeek];
                $texts[] = "自動バックアップが取れていません。最後に取れたのは {$year}{$d->month}月{$d->day}日（{$weekday}）（{$days} 日前）です。";
            } else {
                $texts[] = ['A2' => self::NONE, 'A3' => self::UNKNOWN, 'B' => self::FUTURE][$part];
            }
        }

        return $texts;
    }

    /** 期待した文だけが、1 回ずつ、この順で出ている（ほかのお知らせの文は出ていない） */
    private function assertAlerts(string $code, string $html, int $openDay = 0): void
    {
        $html = $this->visible($html);
        $expected = $this->texts($code, $openDay);
        $position = -1;
        foreach ($expected as $text) {
            $this->assertSame(1, substr_count($html, e($text)), '出るはずの文：'.$text);
            $this->assertGreaterThan($position, strpos($html, e($text)), 'A が先、B が後');
            $position = strpos($html, e($text));
        }
        foreach (['自動バックアップが取れていません', '自動バックアップが取れているか', '今日までの自動バックアップがありません', '先の日付の自動バックアップがあります'] as $mark) {
            $count = count(array_filter($expected, fn (string $text) => str_contains($text, $mark)));
            $this->assertSame($count, substr_count($html, $mark), '「'.$mark.'」の回数（期待 '.($code === '' ? '何も出ない' : $code).'）');
        }
        $hints = count(array_filter($expected, fn (string $text) => $text !== self::FUTURE));
        $this->assertSame($hints, substr_count($html, e(self::HINT)), '添え書きの回数');
    }

    // ---- 状態 × 出来事 ----

    /** 状態を作る。戻り値は調べるフォルダ（読む途中で消すときは $vanishLatest） */
    private function arrange(string $state, bool $vanishLatest = false): BackupFolder
    {
        /** @var list<array{int, string}> $files */
        $files = match ($state) {
            'S1', 'S1次なし' => [[0, 'ok']],
            'S1次が昨日' => [[0, 'ok'], [-1, 'ok']],
            'S1次が3日前' => [[0, 'ok'], [-3, 'ok']],
            'S2' => [[-1, 'ok'], [-2, 'ok']],
            'S3' => [[-2, 'ok'], [-3, 'ok']],
            'S4' => [[-40, 'ok'], [-41, 'ok']],
            'S8' => [[10, 'ok']],
            'S9' => [[10, 'ok'], [-1, 'ok']],
            'S10切れ' => [[0, 'cut'], [-1, 'ok']],
            'S10開けない' => [[0, 'gone'], [-1, 'ok']],
            'S11' => [[0, 'cut'], [-3, 'ok']],
            'S12切れ' => [[0, 'cut'], [-3, 'cut']],
            'S12開けない' => [[0, 'gone'], [-3, 'cut']],
            'S13' => [[-3, 'ok']],
            'S14' => [[0, 'gone'], [-3, 'ok']],
            default => [],
        };
        foreach ($files as [$offset, $kind]) {
            $this->auto($offset, $kind);
        }

        if ($state === 'S5') {
            $this->write('kakeibo-20261224-120000.sql');
            $this->write('kakeibo_restore-20261224-120000-before-restore.sql');
            $this->write($this->fileName(0).'.partial');
            mkdir($this->dir.'/broken');
            $this->write('broken/'.$this->fileName(0));
        }
        if ($state === 'S6') {
            rmdir($this->dir);
        }
        if ($state === 'S7ファイル') {
            rmdir($this->dir);
            file_put_contents($this->dir, 'x');
        }
        if ($state === 'S7読めない') {
            return $this->unreadable();
        }
        if ($state === 'S13') {
            $this->write('restore-in-progress-kakeibo.txt', 'x');
        }

        $vanish = '';
        if ($vanishLatest) {
            // 今日までのいちばん新しいもの。それがなければ、先の日付のもの。
            // いちばん新しいものがもう開けない（gone）状態は、それ自体が「消えた」にあたるので、ほかは消さない
            $past = array_filter($files, fn (array $f) => $f[0] <= 0);
            $target = $past !== [] ? $past : $files;
            if ($target !== []) {
                rsort($target);
                [$offset, $kind] = $target[0];
                $vanish = $kind === 'gone' ? '' : $this->fileName($offset);
            }
        }

        return $this->folder(vanish: $vanish);
    }

    /**
     * 画面設計書の状態 × 出来事の表。列は E1・E2・E3・E4・E5・E6・E7・E8・E9
     * null は「起きない」マス。「データベースを戻す途中」の列は、この機能の外なので除く
     *
     * @return array<string, array{string, string, string}>
     */
    public static function cells(): array
    {
        $table = [
            'S1' => ['', null, '', '', null, '', '', '', ''],
            'S1次が昨日' => ['', null, '', '', '', '', '', '', ''],
            'S1次が3日前' => ['', null, '', '', 'A3', '', '', '', ''],
            'S1次なし' => [null, null, null, null, 'A3', null, null, null, null],
            'S2' => ['', '', 'A1:2', '', 'A3', '', '', '', ''],
            'S3' => ['A1:2', '', 'A1:3', 'A1:2', 'A3', 'A1:2', 'A1:2', 'A1:2', 'A1:2'],
            'S4' => ['A1:40', '', 'A1:41', 'A1:40', 'A3', 'A1:40', 'A1:40', 'A1:40', 'A1:40'],
            'S5' => ['A2', '', 'A2', 'A2', null, 'A2', 'A2', 'A2', 'A2'],
            'S6' => ['A2', '', 'A2', 'A2', null, 'A2', 'A2', 'A2', 'A2'],
            'S7ファイル' => ['A3', null, 'A3', 'A3', null, 'A3', 'A3', 'A3', 'A3'],
            'S7読めない' => ['A3', null, 'A3', 'A3', null, 'A3', 'A3', 'A3', 'A3'],
            'S8' => ['A2 B', 'B', 'A2 B', 'A2 B', 'A2 B', 'A2 B', 'A2 B', 'A2 B', 'A2 B'],
            'S9' => ['B', 'B', 'A1:2 B', 'B', 'A3 B', 'B', 'B', 'B', 'B'],
            'S10切れ' => ['', '', 'A1:2', '', '', '', '', '', ''],
            'S10開けない' => ['', '', 'A3', '', '', '', '', '', ''],
            'S11' => ['A1:3', '', 'A1:4', 'A1:3', 'A3', 'A1:3', 'A1:3', 'A1:3', 'A1:3'],
            'S12切れ' => ['A3', '', 'A3', 'A3', 'A3', 'A3', 'A3', 'A3', 'A3'],
            // 今日の分が開けないあいだは、その日のうちは取れない（画面設計書 5.2 の表の 5）。翌日の分は下の別のテスト
            'S12開けない' => ['A3', null, 'A3', 'A3', 'A3', 'A3', 'A3', 'A3', 'A3'],
            'S13' => ['A1:3', null, 'A1:4', 'A1:3', 'A3', 'A1:3', 'A1:3', 'A1:3', 'A1:3'],
            'S14' => ['A3', null, 'A3', 'A3', 'A3', 'A3', 'A3', 'A3', 'A3'],
        ];
        $cells = [];
        foreach ($table as $state => $row) {
            foreach ($row as $i => $expected) {
                if ($expected !== null) {
                    $event = 'E'.($i + 1);
                    $cells[$state.' × '.$event] = [(string) $state, $event, $expected];
                }
            }
        }

        return $cells;
    }

    #[DataProvider('cells')]
    public function test_状態と出来事の表(string $state, string $event, string $expected): void
    {
        $folder = $this->arrange($state, $event === 'E5');
        $openDay = 0;

        if ($event === 'E6' || $event === 'E7') {
            $this->power();
        }
        $this->bind($folder);

        switch ($event) {
            case 'E1':
            case 'E5':
                $this->assertAlerts($expected, $this->home());
                break;

            case 'E2':
            case 'E3':
            case 'E4':
                // まず開いてから、出来事を起こして開き直す
                $this->home();
                if ($event === 'E2') {
                    if ($state === 'S6') {
                        mkdir($this->dir);
                    }
                    $this->auto(0, 'ok', '150000');
                } elseif ($event === 'E3') {
                    $openDay = 1;
                    $this->travelTo($this->dayAt(1)->setTime(0, 5));
                } else {
                    if ($state === 'S6') {
                        mkdir($this->dir);
                    }
                    if (is_dir($this->dir)) {
                        $this->write('kakeibo-20261224-150000.sql');
                    }
                }
                $this->assertAlerts($expected, $this->home(), $openDay);
                break;

            case 'E6':
                $component = $this->pending($folder);
                $component->call('skip', PendingAmounts::key(Recurring::query()->sole(), CarbonImmutable::parse('2026-12-01')));
                $url = $component->effects['redirect'] ?? '';
                $this->assertStringStartsWith(route('home').'?draft=', $url);
                $this->assertAlerts($expected, $this->home($url));
                break;

            case 'E7':
                $component = $this->pending($folder);
                $key = PendingAmounts::key(Recurring::query()->sole(), CarbonImmutable::parse('2026-12-01'));
                $component->set('amounts.'.$key, 'あ')->call('save')->assertHasErrors('amounts.'.$key)->assertNoRedirect();
                $this->assertAlerts($expected, $component->html());
                break;

            case 'E8':
                // リポジトリのフォルダを動かす（backups も一緒に動く）
                $moved = $this->root.'/moved';
                mkdir($moved);
                if (file_exists($this->dir)) {
                    rename($this->dir, $moved.'/backups');
                }
                $after = $state === 'S7読めない' ? $folder : $this->folder($moved.'/backups');
                $this->bind($after);
                $this->assertAlerts($expected, $this->home());
                break;

            case 'E9':
                $component = $this->pending($folder);
                $this->travelTo($this->dayAt(1)->setTime(9, 0));
                $component->call('$refresh');
                // 読み直していないので、日付も日数も開いた日のまま
                $this->assertAlerts($expected, $component->html());
                break;
        }
    }

    public function test_s12_今日の分が開けず_ほかも切れていても_翌日の分が取れたら何も出ない(): void
    {
        $this->auto(0, 'gone');
        $this->auto(-3, 'cut');
        $this->auto(1);
        $this->travelTo($this->dayAt(1)->setTime(12, 30));
        $this->bind($this->folder());

        $this->assertAlerts('', $this->home(), 1);
    }

    public function test_s1と_s14_翌日の分が取れたら何も出ない(): void
    {
        $this->auto(0, 'gone');
        $this->auto(-3);
        $this->auto(1);
        $this->travelTo($this->dayAt(1)->setTime(12, 30));
        $this->bind($this->folder());

        $this->assertAlerts('', $this->home(), 1);
    }

    public function test_e6_今回はなしのあとは調べ直す(): void
    {
        $this->power();
        $this->auto(-2);
        $component = $this->pending();
        $this->auto(0);
        $this->bind($this->folder());

        $component->call('skip', PendingAmounts::key(Recurring::query()->sole(), CarbonImmutable::parse('2026-12-01')));

        $this->assertAlerts('', $this->home($component->effects['redirect']));
    }

    public function test_t7_まちがい_直して保存_今回はなしでも_a1が出たまま(): void
    {
        $this->power();
        Recurring::factory()->create(['name' => 'ガス代', 'day' => 22, 'is_fixed' => false, 'amount' => null, 'estimated_amount' => 4000, 'start_month' => '2026-12-01']);
        $this->auto(-3);
        $this->bind($this->folder());
        $this->assertAlerts('A1:3', $this->home());
        $month = CarbonImmutable::parse('2026-12-01');
        $power = PendingAmounts::key(Recurring::query()->where('name', '電気代')->sole(), $month);
        $gas = PendingAmounts::key(Recurring::query()->where('name', 'ガス代')->sole(), $month);

        $component = $this->pending();
        $component->set('amounts.'.$power, 'あ')->call('save')->assertHasErrors('amounts.'.$power);
        $this->assertAlerts('A1:3', $component->html());
        $component->set('amounts.'.$power, '9200')->call('save')->assertRedirect(route('home'));
        $this->assertAlerts('A1:3', $this->home());

        $component = $this->pending();
        $component->call('skip', $gas);
        $this->assertAlerts('A1:3', $this->home($component->effects['redirect']));
    }

    public function test_c1_k11_まちがいで戻る描き直しは_あとでフォルダが変わっても同じ文のまま(): void
    {
        $this->power();
        $this->auto(-3);
        $component = $this->pending();
        $this->auto(0);
        $key = PendingAmounts::key(Recurring::query()->sole(), CarbonImmutable::parse('2026-12-01'));

        $component->set('amounts.'.$key, 'あ')->call('save')->call('save');

        $this->assertAlerts('A1:3', $component->html());
    }

    public function test_c2_c3_画面ごとに別の文を持つ(): void
    {
        $this->auto(-3);
        $first = $this->pending();
        $this->auto(0);
        $second = $this->pending();

        $first->call('$refresh');
        $second->call('$refresh');

        $this->assertAlerts('A1:3', $first->html());
        $this->assertAlerts('', $second->html());
    }

    // ---- お知らせのカード（K10・K11・K15） ----

    public function test_お知らせがこれだけでもカードが出る(): void
    {
        $this->auto(-3);

        $component = $this->pending();

        $component->assertSee('お知らせ')->assertDontSeeHtml('d-none')->assertDontSee('金額がまだ');
        $this->assertAlerts('A1:3', $component->html());
        $this->bind($this->folder());
        $this->assertAlerts('A1:3', $this->home());
    }

    public function test_bだけでもカードが出る(): void
    {
        $this->auto(0);
        $this->auto(10);

        $this->pending()->assertSee('お知らせ')->assertDontSeeHtml('d-none');
    }

    public function test_p3_c10_何もないときはカードごと隠れる(): void
    {
        $this->auto(0);

        Livewire::test(PendingAmounts::class, ['backupAlerts' => []])
            ->assertSeeHtml('d-none')
            ->assertDontSee('お知らせ');
        $this->pending()->assertSeeHtml('d-none')->assertDontSee('お知らせ');
    }

    public function test_お知らせのいちばん上に出る(): void
    {
        $this->power();
        $this->auto(-3);
        $this->auto(10);

        $component = Livewire::test(PendingAmounts::class, [
            'backupAlerts' => $this->alertsNow($this->folder()),
            'shortages' => [1 => '生活費の口座'],
            'budgetAlerts' => [['name' => '食費', 'status' => ['budget' => 1000, 'spent' => 2000, 'percent' => 200, 'warn' => true, 'over' => true, 'rest' => -1000]]],
        ]);

        [$a, $b] = $this->texts('A1:3 B');
        $component->assertSeeInOrder(['お知らせ', $a, $b, '生活費の口座 が取っておく額を下回っています', '食費 が予算をこえました', '金額がまだのものが 1 件あります']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function styled(): array
    {
        return ['A1' => ['A1:3'], 'A2' => ['A2'], 'A3' => ['A3'], 'B' => ['B']];
    }

    #[DataProvider('styled')]
    public function test_k15_文は注意の赤で_リンクではなく_添え書きは小さな字(string $code): void
    {
        match ($code) {
            'A1:3' => $this->auto(-3),
            'A3' => $this->auto(0, 'cut'),
            'B' => [$this->auto(0), $this->auto(10)],
            default => null,
        };
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8">'.$this->pending()->html());
        $xpath = new DOMXPath($document);
        $find = function (string $needle) use ($xpath) {
            $nodes = $xpath->query('//text()[contains(., "'.$needle.'")]');
            $this->assertSame(1, $nodes->length, $needle);

            return $nodes->item(0);
        };
        $ancestors = function ($node): array {
            $tags = [];
            $classes = [];
            for ($element = $node->parentNode; $element !== null && $element->nodeType === XML_ELEMENT_NODE; $element = $element->parentNode) {
                $tags[] = $element->nodeName;
                $classes = [...$classes, ...preg_split('/\s+/', $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY)];
            }

            return [$tags, $classes];
        };

        [$tags, $classes] = $ancestors($find(mb_substr($this->texts($code)[0], 0, 12)));
        $this->assertContains('text-danger', $classes);
        $this->assertNotContains('a', $tags);
        $this->assertNotContains('button', $tags);

        if ($code !== 'B') {
            [$tags, $classes] = $ancestors($find('PC を起動した直後なら'));
            $this->assertTrue(in_array('small', $tags, true) || in_array('small', $classes, true), '添え書きが小さな字でない');
            $this->assertNotContains('a', $tags);
        }
    }

    public function test_k11_backup_alerts_はブラウザから書きかえられない(): void
    {
        $component = Livewire::test(PendingAmounts::class, ['backupAlerts' => []]);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set('backupAlerts', [['text' => 'にせ', 'hint' => null]]);
    }

    public function test_k11_札がないときも_あるときも持つ_札には入れない(): void
    {
        $this->power();
        $this->auto(-3);
        $alerts = $this->alertsNow($this->folder());

        // 札がないとき
        Livewire::test(PendingAmounts::class, ['backupAlerts' => $alerts])->assertSet('backupAlerts', $alerts)->assertSet('notice', '');
        // 札があるとき（中に古い文が入っていても使わない）
        session()->put('pending.draft.abc', ['at' => now()->timestamp, 'amounts' => [], 'notice' => '', 'backupAlerts' => [['text' => '古い', 'hint' => null]]]);
        $component = Livewire::test(PendingAmounts::class, ['backupAlerts' => $alerts, 'draft' => 'abc'])->assertSet('backupAlerts', $alerts);

        $component->call('skip', PendingAmounts::key(Recurring::query()->sole(), CarbonImmutable::parse('2026-12-01')));
        $drafts = session('pending.draft');
        $this->assertNotEmpty($drafts);
        $this->assertStringNotContainsString('自動バックアップ', json_encode($drafts, JSON_UNESCAPED_UNICODE));
    }

    // ---- 環境（G1〜G3・G12） ----

    private function counting(): object
    {
        $folder = new class($this->dir) extends BackupFolder
        {
            public int $calls = 0;

            public function files(): ?array
            {
                $this->calls++;

                return parent::files();
            }
        };
        $this->bind($folder);

        return $folder;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function silentEnvironments(): array
    {
        return ['G1 AWS（production）' => ['production'], 'G2 テスト（testing）' => ['testing']];
    }

    #[DataProvider('silentEnvironments')]
    public function test_g1_g2_手元でなければ_調べず何も出ない(string $environment): void
    {
        $folder = $this->counting();
        $this->app['env'] = $environment;

        $response = $this->get('/');

        $this->app['env'] = 'testing';
        $this->assertAlerts('', (string) $response->assertOk()->getContent());
        $this->assertSame(0, $folder->calls);
    }

    public function test_g3_ログインしていない人は_ログインの画面へ移り_調べない(): void
    {
        $folder = $this->counting();
        auth()->logout();
        $this->app['env'] = 'local';

        $response = $this->get('/');

        $this->app['env'] = 'testing';
        $response->assertRedirect('/login');
        $this->assertSame(0, $folder->calls);
    }

    public function test_手元なら調べる(): void
    {
        $folder = $this->counting();

        $this->assertAlerts('A2', $this->home());

        $this->assertGreaterThanOrEqual(1, $folder->calls);
    }

    public function test_g12_config_の値ではなく_app_の環境で見る(): void
    {
        config(['app.env' => 'production']);
        $this->bind($this->folder());

        $this->assertAlerts('A2', $this->home());
    }

    // ---- ホームへの受け渡し（K8・K9・K12・I3） ----

    /** 一覧を読んでいる最中に 0 時をまたぐフォルダ */
    private function crossingMidnight(CarbonImmutable $next, ?string $newFile): BackupFolder
    {
        return new class($this->dir, $next, $newFile) extends BackupFolder
        {
            public function __construct(private string $path, private CarbonImmutable $next, private ?string $newFile)
            {
                parent::__construct($path);
            }

            public function files(): ?array
            {
                Carbon::setTestNow($this->next);
                if ($this->newFile !== null) {
                    file_put_contents($this->path.'/'.$this->newFile, "-- Dump completed\n");
                }

                return parent::files();
            }
        };
    }

    public function test_g13_k9_一覧を読んだあとで今日を決めるので_0時のファイルは_bにならない(): void
    {
        $this->auto(0);
        $this->travelTo($this->dayAt(0)->setTime(23, 59, 59));
        $this->bind($this->crossingMidnight($this->dayAt(1)->setTime(0, 0), $this->fileName(1, '000000')));

        $this->assertAlerts('', $this->home(), 1);
    }

    public function test_k9_a_もほかのカードも_読んだあとの今日で数える(): void
    {
        $this->travelTo($this->dayAt(8)->subSecond()); // 2026-12-31 23:59:59
        $this->auto(6); // 2026-12-30。開き始めた日なら昨日、読んだあとの日なら 2 日前
        $this->bind($this->crossingMidnight($this->dayAt(8)->startOfDay(), null));

        $html = $this->home();

        $this->assertAlerts('A1:2', $html, 8);
        $this->assertStringContainsString('今月（1月）のカレンダー', $html);
    }

    public function test_k12_データベースのトランザクションの前に調べる(): void
    {
        $this->auto(-3);
        $folder = new class($this->dir) extends BackupFolder
        {
            /** @var list<int> */
            public array $levels = [];

            public function files(): ?array
            {
                $this->levels[] = DB::transactionLevel();

                return parent::files();
            }

            public function alerts(?array $files, CarbonImmutable $today): array
            {
                $this->levels[] = DB::transactionLevel();

                return parent::alerts($files, $today);
            }
        };
        $this->bind($folder);
        $level = DB::transactionLevel();

        $this->home();

        $this->assertSame([$level, $level], $folder->levels);
    }

    public function test_c7_i3_読めなくてもほかのカードと金額は変わらない(): void
    {
        $this->bind($this->unreadable());

        $html = $this->home();

        $this->assertAlerts('A3', $html);
        $this->assertStringContainsString('今の残高の合計', $html);
        $this->assertStringContainsString('10,000', $html);
        $this->assertStringContainsString('最近の記録', $html);
    }

    public function test_b12_候補と同じ名前のフォルダがあってもホームは開く(): void
    {
        $this->auto(-3);
        mkdir($this->dir.'/'.$this->fileName(0));
        $this->bind($this->folder());

        $this->assertAlerts('A1:3', $this->home());
    }

    public function test_c11_読み直すたびに調べ直す(): void
    {
        $this->auto(-3);
        $this->bind($this->folder());
        $this->assertAlerts('A1:3', $this->home());

        $this->auto(0);

        $this->assertAlerts('', $this->home());
    }

    /** 毎月 20 日・金額が変わる電気代。12 月から（今日は 24 日なので「金額がまだ」に出る） */
    private function power(): Recurring
    {
        return Recurring::factory()->create([
            'name' => '電気代', 'day' => 20, 'is_fixed' => false, 'amount' => null, 'estimated_amount' => 9000, 'start_month' => '2026-12-01',
        ]);
    }
}
