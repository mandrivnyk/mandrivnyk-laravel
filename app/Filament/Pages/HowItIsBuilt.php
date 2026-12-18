<?php

namespace App\Filament\Pages;

use App\Access\PowerLayout;
use App\Modules\Rental\Filament\Pages\HowRentalWorks;
use App\Support\Docs\UnpushedCommits;
use App\Support\Project\Blueprint;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * docs/tasks/P-380: the page that EXPLAINS how the project is built - by layers, in three levels of zoom, with
 * the trust boundaries drawn and what is not there said out loud. It is the "explanation" of the four kinds of
 * documentation (Diátaxis): the board is the reference, {@see HowRentalWorks}
 * is the how-to, and this was the empty cell. It must not become a second how-to: nothing here says "press".
 *
 * Three rules, each guarded by `HowItIsBuiltTest`:
 *  - the template holds no digit; every number comes from {@see Blueprint}, and the page prints the source beside it;
 *  - the colours are the theme's own variables (no literal of ours in the stylesheet);
 *  - the page writes nothing: it reads files and the framework's registries, and has no action.
 *
 * Prose lives here, facts live in Blueprint. A sentence that would have to change when a number changes is a
 * fact, not prose, and is built from the reader. Access is the one of the Розробка screen: the power
 * "development" (ADR 0028, ADR 0030 §2, PowerLayout). It sits in the same group, "Проєкт".
 */
class HowItIsBuilt extends Page
{
    protected string $view = 'filament.pages.how-it-is-built';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Як влаштований проєкт');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Як влаштований проєкт');
    }

    protected static ?string $slug = 'how-it-is-built';

    /** The group of the Розробка screen, and the entry right after it. */
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('Проєкт');
    }

    protected static ?int $navigationSort = 1001;

    /** Who or what stands outside the compose project. Keys are the names the arrows below use. */
    public const OUTSIDE = [
        'browser' => 'Браузер: покупець, менеджер, контент-менеджер',
        'nova' => 'Нова Пошта',
        'telegram' => 'Telegram',
        'sites' => 'Вітрини, знімок яких знімають',
    ];

    /**
     * What each service of compose.yaml is for. A service in the file with no line here is shown with the gap
     * named, and the guard test fails: the page does not go on being right by being silent.
     */
    public const SERVICE_ROLES = [
        'app' => 'Усе PHP в одному місці: вітрина прокату, адмінка, artisan. Єдина служба, що слухає порт назовні.',
        'queue' => 'Той самий образ, але замість вебсервера працює обробник черги: відкладена робота не гальмує відповіді людині.',
        'scheduler' => 'Той самий образ, що стежить за годинником і запускає заплановане. Заплановане описано в шарі зовнішніх звʼязків.',
        'mariadb' => 'Робоча база. Її том не перестворюють без рішення людини.',
        'mariadb-test' => 'Окрема MariaDB лише для тестів, дані в памʼяті. Перезапуск її спустошує, і це навмисно: дані живуть рівно один прогін.',
        'chrome' => 'Справжній Chrome лише для браузерних тестів (P-395), під профілем: звичайний запуск його не піднімає. Його кермує tools/browser.sh.',
        'redis' => 'Сховище швидких даних. Що саме на ньому тримається — видно в шарі даних, з налаштувань, а не з цього речення.',
        'legacy-db' => 'Копія баз старого сайту. Лише для читання, піднімається на час перенесення й не живе постійно.',
    ];

    /**
     * Arrows of the container level. `kind` picks the line: read-write is solid, read-only is dashed, "by the
     * clock" is dotted. The ends are service names of compose.yaml or keys of {@see OUTSIDE}; the guard test
     * fails on an end that is neither, so a removed service cannot leave an arrow in the air.
     */
    public const EDGES = [
        ['from' => 'browser', 'to' => 'app', 'kind' => 'rw', 'label' => 'запит і відповідь: вітрина й адмінка'],
        ['from' => 'app', 'to' => 'mariadb', 'kind' => 'rw', 'label' => 'читає й пише: каталог, замовлення, клієнти'],
        ['from' => 'app', 'to' => 'redis', 'kind' => 'rw', 'label' => 'швидкі дані, якщо налаштування це обирають'],
        ['from' => 'queue', 'to' => 'mariadb', 'kind' => 'rw', 'label' => 'ті самі дані, що в застосунку'],
        ['from' => 'app', 'to' => 'legacy-db', 'kind' => 'ro', 'label' => 'лише читання, користувач без права запису'],
        ['from' => 'app', 'to' => 'mariadb-test', 'kind' => 'rw', 'label' => 'лише коли йдуть тести'],
        ['from' => 'chrome', 'to' => 'app', 'kind' => 'rw', 'label' => 'лише в браузерному прогоні: заходить на застосунок так, як зайшла б людина'],
        ['from' => 'scheduler', 'to' => 'nova', 'kind' => 'clock', 'label' => 'довідник міст і відділень, за годинником'],
        ['from' => 'app', 'to' => 'telegram', 'kind' => 'out', 'label' => 'повідомлення менеджерові; відповіді не чекає'],
        ['from' => 'app', 'to' => 'sites', 'kind' => 'out', 'label' => 'обхід карти сайту для знімка SEO, за командою'],
    ];

    /** What each arrow kind means: the legend of the container level and of the flows. */
    public const ARROW_KINDS = [
        'rw' => 'читає й пише',
        'ro' => 'лише читає: запису там немає за правами, а не за домовленістю',
        'clock' => 'запускає годинник, не людина',
        'out' => 'застосунок іде назовні сам; ззовні до нього ніхто не дзвонить',
    ];

    /** What each outbound caller found by Blueprint::outboundCallers() is for. Keyed by path. */
    public const OUTBOUND = [
        'app/Modules/Delivery/NovaPoshta/Loader.php' => 'Завантажує довідник Нової Пошти. Говорить із перевізником; запускається нічною задачею або командою вручну.',
        'app/Modules/Orders/Messaging/TelegramChannel.php' => 'Шле повідомлення менеджерові в Telegram. Без токена нічого не робить, і саме так живуть розробка й тести.',
        'app/Modules/Seo/Baseline/PageCrawler.php' => 'Читає сторінки вітрини для знімка SEO.',
        'app/Modules/Seo/Baseline/SitemapFetcher.php' => 'Читає карту сайту, з якої починається обхід.',
        'app/Modules/Seo/Console/Commands/SeoBaselineCommand.php' => 'Команда обходу знімка SEO: читає robots.txt і користується попередніми.',
        'app/Modules/Suppliers/Enrichment/ProductPhotos.php' => 'Завантажує фото товару Tramp у власну медіатеку за посиланнями з прайса постачальника (хост фото лише той, що названий в оферах); у тестах мережі не торкається.',
        'app/Modules/Suppliers/PriceList/Source/PriceListFetcher.php' => 'Качає прайс постачальника за посиланням — за потреби через вхід на його сайті. Говорить лише з адресами, названими в профілі постачальника; у тестах мережі не торкається.',
    ];

    public static function canAccess(): bool
    {
        return PowerLayout::opens(auth()->user(), self::class);
    }

    public function getSubheading(): ?string
    {
        return __('Пояснення, не інструкція: з чого складений проєкт, як частини говорять між собою, де проходять межі довіри і чого свідомо немає. Усі числа тут читаються з джерела в момент відкриття сторінки.');
    }

    protected function blueprint(): Blueprint
    {
        return app(Blueprint::class);
    }

    /** One fact: what is printed, and where it was read from. */
    private function fact(string $key, string $label, string|int $value, string $source): array
    {
        return ['key' => $key, 'label' => $label, 'value' => (string) $value, 'source' => $source];
    }

    /** The three levels of zoom, in order; the heading prints the position, so no ordinal is typed anywhere. */
    public const LEVELS = ['overview', 'containers', 'flows'];

    public function levelNumber(string $level): int
    {
        return array_search($level, self::LEVELS, true) + 1;
    }

    /**
     * @param  list<string>  $ids
     * @return list<array{id: string, label: string, title: string, found: bool}>
     */
    public function refs(array $ids): array
    {
        return array_map(fn (string $id) => $this->ref($id), $ids);
    }

    /** A pointer to an ADR or a card, with the title read from the file; `found` is false for a dead name. */
    public function ref(string $id): array
    {
        $r = $this->blueprint()->reference($id);

        return $r === null
            ? ['id' => $id, 'label' => $id, 'title' => __('файл не знайдено'), 'found' => false]
            : ['id' => $id, 'label' => $r['label'], 'title' => $r['title'], 'found' => true];
    }

    /**
     * Level one: the layers, stacked. Each says in one sentence what it is and carries the facts that can drift.
     *
     * @return list<array{key: string, title: string, text: string, where: string, facts: list<array>}>
     */
    public function layers(): array
    {
        $b = $this->blueprint();
        $services = $b->services();
        $onDemand = array_filter($services, fn ($s) => $s['profiles'] !== []);
        $versions = $b->versions();
        $panel = $b->panel();
        $schedule = $b->schedule();
        $drivers = $b->drivers();
        $legacy = $b->legacyConnections();
        $agents = $b->agents();
        $commands = array_filter($b->commandDescriptions(array_column($this->instruments(), 'command')), fn ($d) => $d !== null);

        return [
            [
                'key' => 'context', 'title' => __('Контекст: хто торкається системи'),
                'text' => __('Покупці приходять на вітрину, менеджери й контент-менеджери працюють в адмінці, обидва через браузер. Зовні система говорить із перевізником, з месенджером менеджера і, для знімка SEO, з вітринами. Старий сайт — не користувач, а джерело даних: з нього читають, у нього не пишуть.'),
                'where' => null,
                'facts' => [
                    $this->fact('powers', __('повноважень, з яких складаються ролі'), count($b->powers()), 'enum App\Access\Power'),
                    $this->fact('storefront_files', __('файли маршрутів вітрин'), implode(', ', $b->storefrontRouteFiles()) ?: __('немає'), __('каталог routes/')),
                ],
            ],
            [
                'key' => 'containers', 'title' => __('Контейнери: з чого запускається'),
                'text' => __('Окремо запускані частини: застосунок, черга, годинник, бази, швидке сховище, копія легасі. Деякі живуть постійно, деякі — лише на вимогу, за профілем.'),
                'where' => 'containers',
                'facts' => [
                    $this->fact('services', __('служб у compose.yaml'), count($services), __('compose.yaml, ключі розділу services')),
                    $this->fact('services_on_demand', __('з них лише на вимогу, за профілем'), count($onDemand), __('compose.yaml, рядки profiles')),
                ],
            ],
            [
                'key' => 'data', 'title' => __('Дані: бази застосунку і легасі лише на читання'),
                'text' => __('Робоча база тримає все, що не повертається з легасі. Тестова — окрема база, а в обгортці прогонів ще й окремий екземпляр у памʼяті. Легасі — бази старого сайту (перелік у рівні контейнерів), до яких застосунок підʼєднаний користувачем без права запису.'),
                'where' => 'data',
                'facts' => [
                    $this->fact('legacy_connections', __('підключень до легасі'), count($legacy), __('config/database.php, імена legacy_*')),
                    $this->fact('legacy_user', __('користувач цих підключень'), implode(', ', array_unique(array_column($legacy, 'username'))) ?: __('немає'), 'config/database.php'),
                    $this->fact('drivers', __('черга / сесії / кеш'), $drivers['queue'].' / '.$drivers['session'].' / '.$drivers['cache'], 'config/queue.php, session.php, cache.php'),
                ],
            ],
            [
                'key' => 'application', 'title' => __('Застосунок: одне ядро, вітрина окремо від адмінки'),
                'text' => __('Один Laravel обслуговує і вітрину прокату, і адмінку. Код розкладений на модулі, кожен володіє своєю частиною бізнесу й своїми екранами адмінки. Вітрина — Blade і рукописний JS; адмінка — Filament, і Livewire живе лише в ній.'),
                'where' => 'application',
                'facts' => [
                    $this->fact('php', 'PHP', $versions['php'], __('версія цього процесу')),
                    $this->fact('laravel', 'Laravel', $versions['laravel'], 'composer.lock'),
                    $this->fact('filament', 'Filament', $versions['filament'], 'composer.lock'),
                    $this->fact('modules', __('модулів у app/Modules'), count($b->modules()), __('каталог app/Modules')),
                    $this->fact('panel_pages', __('сторінок адмінки'), $panel['pages'], __('панель Filament, як вона себе зібрала')),
                    $this->fact('panel_resources', __('ресурсів адмінки'), $panel['resources'], __('панель Filament, як вона себе зібрала')),
                ],
            ],
            [
                'key' => 'outside', 'title' => __('Зовнішні звʼязки: застосунок іде назовні сам'),
                'text' => __('Усе, що виходить за межі системи, — виклик, який запускає сама система, у відомому місці коду: за розкладом, за командою або на подію (повідомлення про заявку). Чи дзвонить хтось у систему ззовні, перевіряє блок «Чого немає», а не це речення.'),
                'where' => 'outside',
                'facts' => [
                    $this->fact('outbound', __('місць у коді, що самі звертаються до мережі'), count($b->outboundCallers()), __('пошук звернень до HTTP-клієнта в каталозі app/')),
                    $this->fact('scheduled', __('запланованих задач'), count($schedule), __('розклад, який тримає фреймворк')),
                    ...array_map(fn ($e) => $this->fact('schedule_'.str_replace(':', '_', $e['command']), __('задача').' '.$e['command'], ($e['time'] ?? __('не раз на добу')).' · '.$e['zone'], 'routes/console.php'), $schedule),
                ],
            ],
            [
                'key' => 'cycle', 'title' => __('Цикл роботи: картка, агент, приймання, публікація'),
                'text' => __('Робота починається з картки в репозиторії, виконується агентом в окремому дереві, перевіряється замірами, приймається людиною й публікується в заведеному порядку. Усталеного шаблону для такого циклу з агентами немає — цей спроєктовано тут.'),
                'where' => 'cycle',
                'facts' => [
                    $this->fact('agents', __('агентів-виконавців'), count($agents), __('каталог .claude/agents')),
                    $this->fact('browser_files', __('файлів браузерних сценаріїв'), count(glob(base_path('tests/Browser/*Test.php')) ?: []), __('каталог tests/Browser')),
                    $this->fact('cards', __('карток на диску'), $b->cards(), __('каталог docs/tasks')),
                    $this->fact('decisions', __('рішень (ADR)'), $b->decisions(), __('каталог docs/decisions')),
                    $this->fact('statuses', __('станів картки'), implode(' → ', $b->cardStatuses()) ?: __('не прочитано'), 'docs/tasks/TEMPLATE.md'),
                    $this->fact('publication', __('рядків у порядку публікації'), count($b->publicationSteps() ?? []), __('CLAUDE.md, блок, що закінчується пушем')),
                ],
            ],
            [
                'key' => 'boundaries', 'title' => __('Межі довіри: де змінюється рівень довіри'),
                'text' => __('Захист описано не списком «у нас є…», а місцями, де змінюється довіра, і тим, що через них проходить. Це найкорисніша з ідей моделювання загроз, бо правила безпеки проєкту виявляються саме межами.'),
                'where' => 'boundaries',
                'facts' => [
                    $this->fact('boundaries', __('меж довіри на цій сторінці'), count($this->boundaries()), __('перелік у класі сторінки')),
                ],
            ],
            [
                'key' => 'instruments', 'title' => __('Прилади: що міряє, а не вгадує'),
                'text' => __('Коли стан можна виміряти, його міряє команда або екран, а не памʼять. Прилади читають ті самі файли, що й люди, і кажуть число або «невідомо», але не «мабуть».'),
                'where' => 'instruments',
                'facts' => [
                    $this->fact('rules', __('правил у перевірці карток'), $b->checkRules(), 'app/Support/Docs/TaskChecker.php'),
                    $this->fact('instruments_found', __('приладів, названих нижче, що справді зареєстровані'), count($commands), __('реєстр команд artisan')),
                ],
            ],
        ];
    }

    /** @return list<string> the modules of app/Modules, by directory */
    public function blueprintModules(): array
    {
        return $this->blueprint()->modules();
    }

    /**
     * Level two, the services: name, profile and role, from compose.yaml with the prose beside it.
     *
     * @return list<array{name: string, profiles: list<string>, role: ?string}>
     */
    public function services(): array
    {
        return array_map(fn ($s) => $s + ['role' => isset(self::SERVICE_ROLES[$s['name']]) ? __(self::SERVICE_ROLES[$s['name']]) : null], $this->blueprint()->services());
    }

    /** @return list<array{from: string, to: string, kind: string, label: string}> */
    public function edges(): array
    {
        return array_map(fn ($e) => ['label' => __($e['label'])] + $e, self::EDGES);
    }

    /** What the container level says about data, in terms the services did not: the application stores, per setting. */
    public function dataNotes(): array
    {
        $b = $this->blueprint();
        $d = $b->drivers();
        $usesRedis = in_array('redis', $d, true);

        return [
            'legacy' => $b->legacyConnections(),
            'drivers' => $d,
            'redis_sentence' => $usesRedis
                ? __('Швидке сховище справді працює: принаймні одна з функцій — черга, сесії чи кеш — налаштована на нього.')
                : __('Швидке сховище піднято, але жодна з функцій — черга, сесії чи кеш — на нього не налаштована: воно стоїть без роботи.'),
        ];
    }

    /** @return list<array{path: string, role: ?string, known: bool}> */
    public function outbound(): array
    {
        return array_map(fn ($p) => ['path' => $p, 'role' => isset(self::OUTBOUND[$p]) ? __(self::OUTBOUND[$p]) : null, 'known' => isset(self::OUTBOUND[$p])], $this->blueprint()->outboundCallers());
    }

    /** @return list<array{command: string, time: ?string, zone: string}> */
    public function schedule(): array
    {
        return $this->blueprint()->schedule();
    }

    /**
     * Level three: the named flows. A step names who acts and what happens; `cross` is the key of the trust
     * boundary the step crosses, which links it to the section of the boundaries.
     *
     * @return list<array{key: string, title: string, lead: string, steps: list<array{who: string, what: string, cross: ?string}>}>
     */
    public function flows(): array
    {
        return [
            [
                'key' => 'buyer', 'title' => __('Запит покупця'),
                'lead' => __('Що відбувається, коли людина відкриває сторінку прокату й залишає заявку. Це вигляд виконання: те, чого не видно ні на схемі контейнерів, ні в переліку модулів.'),
                'steps' => [
                    ['who' => __('Браузер'), 'what' => __('Просить сторінку на адресі вітрини. Адреса й слеш у кінці збережені з легасі, решта старих адрес веде через перенаправлення.'), 'cross' => 'browser'],
                    ['who' => __('Маршрут вітрини'), 'what' => __('Обирає мову за префіксом адреси, а контролер віддає справу модулю Sites: каталог, кошик, оформлення.'), 'cross' => null],
                    ['who' => __('Модулі Rental і Sites'), 'what' => __('Рахують ціну й зайнятість за правилами, перенесеними з легасі один до одного, і читають каталог із робочої бази.'), 'cross' => null],
                    ['who' => 'Blade', 'what' => __('Збирає HTML. Вітрина не вантажить фреймворку на клієнті: калькулятор — один рукописний файл.'), 'cross' => null],
                    ['who' => __('Оформлення заявки'), 'what' => __('Записує заявку як замовлення зі статусом, після чого модуль Orders сповіщає менеджера каналами з налаштувань. Збій каналу не відміняє заявки.'), 'cross' => null],
                    ['who' => __('Менеджер'), 'what' => __('Бачить заявку в адмінці, телефонує, і далі працює вже за правилами прокату. Онлайн-оплати немає: реквізити надсилають вручну.'), 'cross' => 'browser'],
                ],
            ],
            [
                'key' => 'night', 'title' => __('Нічне завантаження довідника'),
                'lead' => __('Єдина запланована задача й єдиний випадок, коли система сама ходить до чужої служби за даними. Покупець у цей ланцюжок не входить: форма оформлення читає вже завантажене.'),
                'steps' => [
                    ['who' => __('Годинник'), 'what' => __('Служба-планувальник будить задачу в призначений час за київським годинником, а не за годинником бази.'), 'cross' => null],
                    ['who' => __('Умова запуску'), 'what' => __('Без ключа перевізника задача не стартує й нічого не пише: відсутній ключ — стан налаштування, а не збій.'), 'cross' => null],
                    ['who' => __('Завантажувач'), 'what' => __('Ходить до служби перевізника з обмеженнями за часом і повторами та оновлює таблиці довідника.'), 'cross' => null],
                    ['who' => __('Форма оформлення'), 'what' => __('Читає міста й відділення з наших таблиць. Під час відповіді людині мережі ніхто не торкається.'), 'cross' => null],
                    ['who' => __('Адмінка'), 'what' => __('Показує, коли довідник оновлювали востаннє, щоб застарілий стан не виглядав свіжим.'), 'cross' => null],
                ],
            ],
            [
                'key' => 'card', 'title' => __('Життя картки'),
                'lead' => __('Цикл, якого в людства немає готового шаблону: хто пише картку, хто виконує, в якій ізоляції, чим, і як приймають. Усе, що тут зроблено, залишається в репозиторії текстом.'),
                'steps' => [
                    ['who' => __('Архітектор'), 'what' => __('Пише картку з метою, межами й критерієм «готово». Картка — файл у репозиторії, і тільки він. Статус картки міняє не виконавець.'), 'cross' => null],
                    ['who' => __('Промпт'), 'what' => __('Складається з дошки, а не з памʼяті: перед запуском читається статус карток у файлах.'), 'cross' => null],
                    ['who' => __('Агент у своєму дереві'), 'what' => __('Працює в окремій копії репозиторію зі своєю базою тестів. Права агента задані його файлом, не проханням у промпті.'), 'cross' => 'agent'],
                    ['who' => __('Тести'), 'what' => __('Звичайна збірка йде на окремій базі в памʼяті. Правило доводиться поломкою в окремому дереві, а не проходженням; а для правила про показ доведення інше — знімок і твердження про видимість, бо швидка збірка показу не бачить. Браузерний прогін — окремий рід, у цей ланцюжок не входить і запускається окремо (блок «Два роди прогону» вище, у рівні контейнерів).'), 'cross' => null],
                    ['who' => __('Звіт і приймання'), 'what' => __('Агент звітує, не маючи права ставити статус. Людина перевіряє замір, а не слово.'), 'cross' => null],
                    ['who' => __('Спільне дерево'), 'what' => __('Результат потрапляє в спільне дерево комітом названих шляхів. Ціла тека і «додати все» заборонені.'), 'cross' => 'tree'],
                    ['who' => __('Публікація'), 'what' => __('Дошка, дати, звіт і копія оновлюються одним порядком; наприкінці — відправлення на віддалене сховище після перевірки секретів.'), 'cross' => 'origin'],
                ],
            ],
        ];
    }

    /**
     * docs/tasks/P-400: there are two kinds of test run, and the page says which is which, what each can prove and what
     * it cannot. The figures in the text are MEASURED and DATED; the page's rule is that prose may lag, so the date is
     * printed with each. The live count of browser files is a fact of the cycle layer, read from the directory.
     *
     * @return list<array{key: string, title: string, how: string, can: string, cannot: string, cost: string}>
     */
    public function runKinds(): array
    {
        return [
            [
                'key' => 'fast', 'title' => __('Звичайна збірка'),
                'how' => __('Команда artisan test, найчастіше через обгортку з чотирма процесами; входить у вхід перед публікацією. Бази — окремий екземпляр у памʼяті.'),
                'can' => __('Логіку: правила, ціни, права, відповіді сервера, розмітку як текст. Читає CSS-файл і каже, що правило в ньому є.'),
                'cannot' => __('Показ: чи елемент на екрані, чи щось відрізано, чи сторінка не зсунулась убік, чи правило стилів справді слухається браузера. Пікселів ця збірка не бачить.'),
                'cost' => __('Зміряно 2026-10-20 сесією в тихому контейнері: 142 с на 4 158 тестів і 38 048 перевірок.'),
            ],
            [
                'key' => 'browser', 'title' => __('Браузерний прогін'),
                'how' => __('Скрипт tools/browser.sh: справжній Chrome у службі під профілем, застосунок окремим процесом, та сама тестова база в памʼяті. Не входить ні в звичайну збірку, ні у вхід перед публікацією — його запускає людина після зміни стилю чи розкладки.'),
                'can' => __('Показ: спитати в сторінки її справжню ширину, чи елемент відображений, і зберегти знімок, який можна відкрити.'),
                'cannot' => __('Усе інше. Це три названі борги, а не «екран цілий»: ні решти екранів, ні інших розмірів вікна, ні Safari, ні сенсорних екранів. Сам Chrome тут — образ в Xvfb, не браузер власника, тож шрифти й смуга прокрутки можуть відрізнятися. Логіку правил він не доводить; червоне тут — про пікселі.'),
                'cost' => __('Зміряно 2026-10-20 сесією: 35 с на 5 випадків і 56 перевірок, коли Chrome стартує холодним (перед виправленням P-398 було 28 с на 4 випадки; якщо Chrome вже піднятий — 12–17 с). У розрахунку на один тест це значно дорожче за звичайну збірку.'),
            ],
        ];
    }

    /**
     * The lesson in five short parts: the class of statements the fast run cannot make, how long we did not know, what
     * the first run found, the price, and the rule that follows from the price.
     *
     * @return array{class: string, history: string, finding: string, price: string, rule: string, ref: string}
     */
    public function runLesson(): array
    {
        return [
            'class' => __('Є клас тверджень, яких швидка збірка зробити не може. Не з лінощів: вони про показ, а тест на PHP читає розмітку та відповідь сервера й не бачить жодного пікселя.'),
            'history' => __('Поки ока не було, ми цього не знали. Двічі в картках стояло «цього тест довести не може» (P-391, P-390) — чесно, але це було визнання відсутнього сторожа. Коли сьома вкладка налаштувань зсунула смугу вбік і відрізала першу, власник помітив це за кілька хвилин; тести того дня (4 108 — історичне число з картки P-395) не побачили нічого.'),
            'finding' => __('Перший же прогін знайшов дефект, якого не шукали: крок доставки показував поля всіх способів разом. Жоден сценарій цього не стверджував — його побачили на знімку, а не в твердженні. Дефект виправлено: тепер прогін бачить жодного поля на самовивозі та рівно три власні при Новій Пошті.'),
            'price' => __('Ціна не прихована: на 2026-10-20 це 35 с на 5 випадків, тобто від 3 до 7 с на випадок залежно від холодного старту. Якби сценаріїв була сотня, прогін тривав би хвилин від пʼяти до дванадцяти (екстраполяція цих чисел, не замір), і його перестали б запускати.'),
            'rule' => __('Звідси правило. Місце в браузерному прогоні дістає лише той сценарій, чиє твердження швидка збірка зробити неспроможна. Що доводиться з розмітки чи з відповіді сервера, лишається швидким. Браузерний прогін доповнює звичайну збірку, а не замінює її.'),
            'ref' => 'P-398',
        ];
    }

    /** @return list<array{command: string, note: string}>|null the order of CLAUDE.md, line by line; null when its block is not found */
    public function publication(): ?array
    {
        return $this->blueprint()->publicationSteps();
    }

    /** @return list<array{name: string, model: string, tools: list<string>, writes: bool}> */
    public function agents(): array
    {
        return $this->blueprint()->agents();
    }

    /**
     * The trust boundaries. Each says what crosses, what is forbidden there and what holds the prohibition;
     * `facts` are read live, so a boundary that stopped being true shows it.
     *
     * @return list<array{key: string, from: string, to: string, crosses: string, forbidden: string, held: string, facts: list<array>, refs: list<string>}>
     */
    public function boundaries(): array
    {
        $b = $this->blueprint();
        $legacy = $b->legacyConnections();
        $agents = $b->agents();
        $readOnlyAgents = array_column(array_filter($agents, fn ($a) => ! $a['writes']), 'name');
        $git = UnpushedCommits::measure((string) config('development.git_root'));
        $legacyService = collect($b->services())->firstWhere('name', 'legacy-db');

        return [
            [
                'key' => 'browser', 'from' => __('Браузер'), 'to' => __('Застосунок'),
                'crosses' => __('Запити людей: сторінки вітрини, вхід в адмінку, форми. Єдине місце, куди нетривіальний ввід приходить від невідомих людей.'),
                'forbidden' => __('Жодного екрана адмінки без повноваження, яке дала роль. Роль без жодного повноваження в панель не пускає взагалі. Вхід без пароля існує лише там, де і база, і середовище кажуть, що це розробка.'),
                'held' => __('Повноваження — закритий перелік у коді, а що воно відкриває, записано в одному місці й перевіряється тестом на повноту. Захист від підробки запитів вшитий у перелік проміжних обробників панелі.'),
                'facts' => [
                    $this->fact('boundary_powers', __('повноважень у закритому переліку'), count($b->powers()), 'enum App\Access\Power'),
                    $this->fact('boundary_passwordless', __('вхід без пароля у цьому середовищі'), $b->passwordlessRouteExists() ? __('зареєстрований') : __('не зареєстрований'), __('таблиця маршрутів')),
                ],
                'refs' => ['0028', '0031'],
            ],
            [
                'key' => 'legacy', 'from' => __('Застосунок'), 'to' => __('Легасі-бази'),
                'crosses' => __('Запити на читання під час перенесення даних і звірок: каталог, замовлення, зображення.'),
                'forbidden' => __('Будь-який запис. Копія легасі — джерело істини для перенесення, а не робоча база, і від застосунку її відділяє право, а не обіцянка.'),
                'held' => __('Користувач підключення не має прав на запис ні на одну таблицю. Служба легасі стоїть за профілем і за замовчуванням не запускається.'),
                'facts' => [
                    $this->fact('boundary_legacy_users', __('користувач підключень до легасі'), implode(', ', array_unique(array_column($legacy, 'username'))) ?: __('немає'), 'config/database.php'),
                    $this->fact('boundary_legacy_profile', __('профіль служби легасі'), $legacyService ? (implode(', ', $legacyService['profiles']) ?: __('без профілю: запускається завжди')) : __('служби немає'), 'compose.yaml'),
                ],
                'refs' => ['0029', '0034'],
            ],
            [
                'key' => 'agent', 'from' => __('Агент'), 'to' => __('Його інструменти'),
                'crosses' => __('Виклики інструментів сесії: читання, пошук, запис, оболонка.'),
                'forbidden' => __('Дослідницький агент не має ні запису, ні оболонки, тож не може нічого змінити, навіть якщо попросити. Ніхто не пише в копії легасі, не читає секрети з файла оточення і не запускає масових прибирань Docker.'),
                'held' => __('Інструменти задані у файлі агента, а не в тексті промпта: це найсильніше з місць. Поруч — правила заборони в налаштуваннях сесії, а під ними — права файлової системи й бази.'),
                'facts' => [
                    $this->fact('boundary_readonly_agents', __('агенти без запису й оболонки'), implode(', ', $readOnlyAgents) ?: __('немає'), __('каталог .claude/agents, поле tools')),
                    $this->fact('boundary_deny', __('правил заборони в налаштуваннях сесії'), $b->denyRules(), '.claude/settings.json'),
                ],
                'refs' => [],
            ],
            [
                'key' => 'tree', 'from' => __('Сесія'), 'to' => __('Спільне дерево'),
                'crosses' => __('Зміни файлів і коміти. Сесій може бути більше однієї, а дерево спільне, і система контролю версій від зіткнення не рятує, поки зміни не закомічені.'),
                'forbidden' => __('Додавати все підряд чи цілу теку; ховати, скидати й чистити чуже; лишати власні тимчасові файли в дереві. Межа між роботами — коміт, а не намір.'),
                'held' => __('Домовленість, записана в CLAUDE.md: названі шляхи й форма коміта, що бере лише їх. Її тримає не право і не тест, тож порушення вже траплялися, і ловили їх за наслідками.'),
                'facts' => [
                    $this->fact('boundary_add_all', __('заборону «додати все» записано в CLAUDE.md'), $b->claudeMdSays('git add -A') ? __('так') : __('ні'), 'CLAUDE.md'),
                    $this->fact('boundary_worktrees', __('окремих дерев агентів зараз'), $b->agentWorktrees(), __('каталог .claude/worktrees')),
                ],
                'refs' => [],
            ],
            [
                'key' => 'origin', 'from' => __('Сервер'), 'to' => __('Віддалене сховище'),
                'crosses' => __('Коміти гілки main, і лише вона.'),
                'forbidden' => __('Секрети, дампи, файли оточення, гілки агентів; автоматичне відправлення за розкладом. Копія має бути наслідком приймання, а не годинника.'),
                'held' => __('Перевірка секретів записана в CLAUDE.md як частина правила перед відправленням. Відставання копії видно числом на екрані «Розробка»: нуль читається як «свіжа», а «невідомо» нулем не читається.'),
                'facts' => [
                    $this->fact('boundary_unpushed', __('стан копії'), $git->sentence(), __('git, локальне посилання на origin/main')),
                    $this->fact('boundary_env_ignored', __('файл оточення в .gitignore'), $b->envIsIgnored() ? __('так') : __('ні'), '.gitignore'),
                    $this->fact('boundary_secrets', __('секретів зі значенням у .env.example'), $b->secretValuesInExample(), '.env.example'),
                ],
                'refs' => [],
            ],
        ];
    }

    /**
     * The instruments: a command (or a screen) and what it is the instrument of. The description is the one the
     * command declares for itself, read from the registry, so it cannot disagree with the command.
     *
     * @return list<array{command: string, role: string}>
     */
    public function instruments(): array
    {
        return [
            ['command' => 'docs:tasks:check', 'role' => __('Звіряє картки з дошкою, між собою й із файлом дат. Блокує публікацію, коли документи кажуть неправду про стан.')],
            ['command' => 'docs:tasks:report', 'role' => __('Складає зведення з карток і дат: відхилення, час, очікування.')],
            ['command' => 'deps:audit', 'role' => __('Питає в бази відомих вразливостей про залежності. До появи цього приладу залежності не перевіряв ніхто.')],
            ['command' => 'runs:leftovers', 'role' => __('Показує, що прогони тестів залишили після себе: бази, процеси, незакомічене. Нічого не змінює без прямого прапорця.')],
            ['command' => 'rental:catalogue:verify-all', 'role' => __('Звіряє перенесений каталог із легасі всіма звірками підряд і не зупиняється на першій невдалій.')],
            ['command' => 'sites:snapshot:parity', 'role' => __('Порівнює, що відповідає наша вітрина, зі знімком продакшну.')],
            ['command' => 'seo:baseline', 'role' => __('Знімає SEO-знімок вітрини обходом карти сайту; окремий прилад порівнює знімки.')],
            ['command' => 'nova-poshta:load', 'role' => __('Завантажує довідник, а з прапорцем стану лише каже, наскільки він свіжий, нікого не питаючи.')],
        ];
    }

    /** @return array<string, ?string> command => the description the command declares, null when not registered */
    public function instrumentDescriptions(): array
    {
        return $this->blueprint()->commandDescriptions(array_column($this->instruments(), 'command'));
    }

    /**
     * Level nine, not a layer: what is not there, each with the reason and where it was decided. The probe says
     * whether the thing has appeared since; if it has, the paragraph says it is out of date.
     *
     * @return list<array{key: string, title: string, why: string, refs: list<string>, found: list<string>}>
     */
    public function absences(): array
    {
        $found = $this->blueprint()->presences();

        return [
            [
                'key' => 'ci', 'title' => __('Автоматичної збірки (CI) немає'),
                'why' => __('Рішення про CI в репозиторії не записано, тож це борг, а не відмова. Збірку запускає сесія перед прийманням, і вхід у неї спільний, тож CI мав би його лише викликати, а не описувати збірку вдруге.'),
                'refs' => ['P-375'], 'found' => $found['ci'],
            ],
            [
                'key' => 'monitoring', 'title' => __('Моніторингу немає'),
                'why' => __('Тому проєкт не кладе на фонову роботу нічого несучого: відкладене надсилання ділової обіцянки вирішили не віддавати черзі, бо воркер, що тихо став, ніхто б не побачив. Це борг, який визначає архітектуру навколо себе.'),
                'refs' => ['P-376'], 'found' => $found['monitoring'],
            ],
            [
                'key' => 'webhook', 'title' => __('Вхідних webhook немає'),
                'why' => __('Ззовні немає кому дзвонити: оплат немає, а довідник перевізника система бере сама, за розкладом, а не отримує пуш.'),
                'refs' => ['0010', 'P-343'], 'found' => $found['webhook'],
            ],
            [
                'key' => 'payments', 'title' => __('Онлайн-оплат немає'),
                'why' => __('Реквізити надсилають вручну після дзвінка, а надходження відмічає менеджер. Повний номер картки перевів би систему в зону вимог до платіжних даних — ціну такої помилки називає рішення про заставу. Передоплата — розрахунок за правилом, не записаний платіж.'),
                'refs' => ['0010', '0015', '0027'], 'found' => $found['payments'],
            ],
            [
                'key' => 'sms', 'title' => __('СМС немає'),
                'why' => __('Продакшн працював без СМС увесь свій вік: текст був написаний, а каналу не було ніколи. Зроблено шов — додати канал означає один клас і рядок у налаштуванні, — але не сам канал; рішення про нього після запуску.'),
                'refs' => ['P-376'], 'found' => $found['sms'],
            ],
        ];
    }
}
