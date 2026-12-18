<?php

namespace Tests\Feature\Users;

use App\Access\Actions\CreateRole;
use App\Access\Power;
use App\Access\PowerLayout;
use App\Access\PowerMenu;
use App\Filament\Resources\Roles\RoleResource;
use App\Models\User;
use App\Modules\Rental\Filament\Resources\Locations\LocationResource;
use App\Modules\Rental\Policies\DepositPolicy;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionClass;
use ReflectionMethod;
use Tests\Concerns\FindsAbilitiesAndScreens;
use Tests\TestCase;

/**
 * P-276: the role form says, under each tick, which menu entries it opens - read from the layout, not
 * written beside it - and this card changed nobody's access.
 */
class PowerMenuTest extends TestCase
{
    use FindsAbilitiesAndScreens;
    use RefreshDatabase;

    private const SNAPSHOT = __DIR__.'/fixtures/access-before-p276.json';

    protected function setUp(): void
    {
        parent::setUp();

        // P-673: as a member of staff with no language of his own sees the panel. The labels are
        // `__()` now, and this test reads the menu WITHOUT a request, so no middleware pins the
        // language and `app.locale` - `en`, the state nobody is ever in - would answer instead. Over
        // HTTP the panel pins it itself (SetAdminLocale), and `AdminLocaleTest` holds that `en` is
        // still what an untouched application says, so the pin stays here and not in `Tests\TestCase`.
        app()->setLocale((string) config('locales.default'));

        DB::table('users')->delete();
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));
    }

    private function holding(array $powers): User
    {
        $role = (new CreateRole)(null, 'Тестова', $powers);

        return User::factory()->staff()->create(['role' => $role->code]);
    }

    /** @return array<string, list<string>> who => every ability allowed and every panel screen opened */
    private function everyoneAnswers(): array
    {
        $people = ['roleless' => User::factory()->staff()->create(['role' => null]), 'full access' => User::factory()->fullAccess()->create()];
        foreach (Power::cases() as $power) {
            $people['only '.$power->value] = $this->holding([$power->value]);
        }

        $answers = [];
        foreach ($people as $who => $user) {
            $this->actingAs($user);
            $allowed = [];
            foreach ($this->discoveredAbilities() as $item) {
                [$class, $method] = explode('::', $item);
                $parameters = (new ReflectionMethod($class, $method))->getParameters();
                $arguments = [$user];
                if (isset($parameters[1])) {
                    $arguments[] = (new ReflectionClass($parameters[1]->getType()->getName()))->newInstanceWithoutConstructor();
                }
                if ((new $class)->$method(...$arguments)) {
                    $allowed[] = 'ability '.$item;
                }
            }
            $panel = Filament::getPanel('admin');
            foreach ([...$panel->getResources(), ...$panel->getPages()] as $screen) {
                if ($screen::canAccess()) {
                    $allowed[] = 'screen '.$screen;
                }
            }
            sort($allowed);
            $answers[$who] = $allowed;
        }

        return $answers;
    }

    public function test_nobody_gained_or_lost_a_screen_or_an_ability(): void
    {
        $answers = $this->everyoneAnswers();

        if (getenv('P276_DUMP')) {
            file_put_contents(getenv('P276_DUMP'), json_encode($answers, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        $this->assertSame(json_decode(file_get_contents(self::SNAPSHOT), true), $answers);
        $this->assertGreaterThan(40, count($answers['full access']), 'the comparison is not empty');
    }

    public function test_all_eight_lists_are_in_the_words_of_the_menu(): void
    {
        $this->assertSame([
            'clients' => ['Клієнти'],
            'orders' => ['Замовлення'],
            'rental' => ['Видача й повернення', 'Дошка зайнятості'],
            'deposits' => ['Застави'],
            'fleet' => ['Парк одиниць'],
            'catalogue' => [],
            'setup' => ['Чого не вистачало', 'Налаштування прокату', 'Вкладки дошки', 'Статуси замовлень', 'Позначки дошки', 'Відповідність моделей', 'Місткість моделей', 'Довідник Нової пошти', 'Постачальники', 'Текстові сторінки', 'Статті блогу'],
            'development' => ['Розробка', 'Як влаштований проєкт', 'Інструкція нового проекту'],
        ], collect(Power::cases())->mapWithKeys(fn (Power $p) => [$p->value => PowerMenu::screensOf($p)])->all());
    }

    public function test_a_screen_added_to_the_layout_appears_in_the_list_with_no_other_change(): void
    {
        $homes = PowerLayout::homes();
        $homes['catalogue'][] = LocationResource::class;
        $homes['clients'][] = DepositPolicy::class.'::viewAny';

        $this->assertSame(['Локації'], PowerMenu::screensOf(Power::Catalogue, $homes));
        $this->assertSame(['Застави', 'Клієнти'], PowerMenu::screensOf(Power::Clients, $homes));
        $this->assertSame([], PowerMenu::screensOf(Power::Catalogue), 'the real layout is not touched');
    }

    public function test_every_listed_word_is_really_in_the_menu_of_a_user_who_holds_only_that_power(): void
    {
        foreach (Power::cases() as $power) {
            $this->actingAs($this->holding([$power->value]));
            app()->forgetInstance(NavigationManager::class);
            $menu = collect(Filament::getPanel('admin')->getNavigation())
                ->flatMap(fn ($group) => $group->getItems())
                ->map(fn ($item) => $item->getLabel())->all();

            foreach (PowerMenu::screensOf($power) as $word) {
                $this->assertContains($word, $menu, 'the list under «'.$power->label().'» promises «'.$word.'», the menu does not show it');
            }
        }
    }

    public function test_the_form_shows_the_list_under_every_tick_in_the_page_body(): void
    {
        $role = (new CreateRole)(null, 'Подивитись', ['rental']);
        $this->actingAs(User::factory()->fullAccess()->create());

        $body = $this->text($this->get(RoleResource::getUrl('edit', ['record' => $role]))->assertOk()->getContent());

        $this->assertStringContainsString('Прокат Відкриває: Видача й повернення, Дошка зайнятості.', $body);
        $this->assertStringContainsString('Розробка Відкриває: Розробка, Як влаштований проєкт, Інструкція нового проекту.', $body);
        $this->assertStringContainsString('Застави Відкриває: Застави.', $body);
        $this->assertStringContainsString('Клієнти та їхні дані Відкриває: Клієнти.', $body);
        $this->assertStringContainsString('Парк одиниць Відкриває: Парк одиниць.', $body);
        $this->assertStringContainsString('Наладка Відкриває: Чого не вистачало, Налаштування прокату, Вкладки дошки, Статуси замовлень, Позначки дошки, Відповідність моделей, Місткість моделей, Довідник Нової пошти, Постачальники, Текстові сторінки, Статті блогу.', $body);
    }

    public function test_catalogue_says_it_opens_nothing(): void
    {
        $role = (new CreateRole)(null, 'Подивитись', []);
        $this->actingAs(User::factory()->fullAccess()->create());

        $body = $this->text($this->get(RoleResource::getUrl('edit', ['record' => $role]))->assertOk()->getContent());

        $this->assertStringContainsString('Каталог Не відкриває жодного екрана: поки що нічого не стереже, тож екрани «Каталог» бачить кожен працівник — з цією галочкою й без неї.', $body);
        $this->assertSame(1, substr_count($body, 'Не відкриває жодного екрана'), 'only the catalogue is empty');
    }

    public function test_the_form_says_roles_and_users_come_only_with_full_access(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        $body = $this->text($this->get(RoleResource::getUrl('create'))->assertOk()->getContent());

        $this->assertStringContainsString('«Ролі», «Користувачі» і «Журнал» не дає жодна галочка — їх відкриває лише повний доступ.', $body);
    }
}
