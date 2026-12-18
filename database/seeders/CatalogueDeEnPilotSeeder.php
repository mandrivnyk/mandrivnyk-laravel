<?php

namespace Database\Seeders;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Database\Seeder;

/**
 * docs/tasks/P-678, docs/translations/de-en.md: the PILOT of the German and English catalogue - the
 * names of the 55 active sections and of the first 12 published products.
 *
 * Why a seeder and not the admin forms (P-674 opened them): 134 strings typed one at a time is hours
 * of clicking, and the point of the pilot is to measure the PROCESS, not to prove the form works.
 * Everything after the pilot is the owner's call, and the rules below are what make it safe to run.
 *
 * **These are DRAFTS.** They were written by the main session, not by a native speaker, and nothing
 * here is marked as checked - there is nowhere to mark it, and inventing a place was outside the
 * card (see the fork named in `docs/translations/de-en.md`). The terminology is exactly where a
 * draft goes wrong while looking right: `Steigeisen` for «кішки», `Gamaschen` for «бахіли»,
 * `Taschenlampen` for «ліхтарики» - each is a guess a native speaker confirms or replaces.
 *
 * What it writes, and what it refuses to touch, the same rules the Ukrainian seeder follows:
 *
 *  - no row in that language - created;
 *  - a row whose `name` is empty or blank - filled;
 *  - any other row - LEFT ALONE. A word somebody has already typed is somebody's choice, and the
 *    whole purpose of the native check is to produce exactly such words; a seeder that overwrote
 *    them would erase the review it exists to invite.
 *
 * So the second run changes nothing, and the owner's corrections survive every later run.
 *
 * Keyed by `slug`, which survives a reimport; ids do not.
 */
class CatalogueDeEnPilotSeeder extends Seeder
{
    /** @var array<string, array{de: string, en: string}> category slug => the drafted names */
    public const CATEGORIES = [
        'prokat-arenda-palatok-kiev' => ['de' => 'Zelte mieten', 'en' => 'Tent rental'],
        'arenda-prokat-ryukzakov-kiev' => ['de' => 'Rucksäcke mieten', 'en' => 'Backpack rental'],
        'prokat-arenda-spalnikov-kiev' => ['de' => 'Schlafsäcke mieten', 'en' => 'Sleeping bag rental'],
        'arenda-prokat-kovrikov-kiev' => ['de' => 'Isomatten mieten', 'en' => 'Sleeping mat rental'],
        'prokat-trekkingovye-palki' => ['de' => 'Trekkingstöcke mieten', 'en' => 'Trekking pole rental'],
        'prokat-poncho-ot-dogdya' => ['de' => 'Regenponchos mieten', 'en' => 'Rain poncho rental'],
        'prokat-gorelok' => ['de' => 'Kocher mieten', 'en' => 'Camping stove rental'],
        'prokat-tentov-Kiev' => ['de' => 'Tarps und Pavillons mieten', 'en' => 'Tarp and gazebo rental'],
        'prokat-kotelkov-Kiev' => ['de' => 'Kochgeschirr mieten', 'en' => 'Cookware rental'],
        'prokat-veloryukzakov-kiev' => ['de' => 'Fahrradrucksäcke mieten', 'en' => 'Cycling backpack rental'],
        'prokat-bakhil' => ['de' => 'Gamaschen mieten', 'en' => 'Gaiter rental'],
        'prokat-fonarikov-v-Kieve' => ['de' => 'Taschenlampen mieten', 'en' => 'Flashlight rental'],
        'prokat-shlemov-kasok' => ['de' => 'Kletterhelme mieten', 'en' => 'Climbing helmet rental'],
        'prokat-mebeli-dlya-otdykha' => ['de' => 'Campingmöbel mieten', 'en' => 'Camping furniture rental'],
        'prokat-mangala-s-shampurami' => ['de' => 'Grill mit Spießen mieten', 'en' => 'Barbecue and skewer rental'],
        'prokat-toporikov-pily-turisticheskoy-Kiev' => ['de' => 'Beile und Sägen mieten', 'en' => 'Axe and saw rental'],
        'prokat-germomeshkov-Kiev' => ['de' => 'Packsäcke mieten', 'en' => 'Dry bag rental'],
        'prokat-termosumok-kiev' => ['de' => 'Kühlboxen und Kühltaschen mieten', 'en' => 'Cool box and cooler bag rental'],
        'prokat-snegostupov-kiev' => ['de' => 'Schneeschuhe mieten', 'en' => 'Snowshoe rental'],
        'prokat-chekhlov-Kiev' => ['de' => 'Ski- und Snowboardtaschen mieten', 'en' => 'Ski and snowboard bag rental'],
        'prokat-begovykh-lyzh-Kiev' => ['de' => 'Langlaufski mieten', 'en' => 'Cross-country ski rental'],
        'prokat-koshek-Kiev' => ['de' => 'Steigeisen mieten', 'en' => 'Crampon rental'],
        'prokat-turisticheskogo-snaryazheniya-Kiev' => ['de' => 'Trekkingausrüstung mieten', 'en' => 'Hiking gear rental'],
        'prokat-gornolyzhnogo-snaryazheniya-Kiev' => ['de' => 'Skiausrüstung mieten', 'en' => 'Ski gear rental'],
        'prokat-alpinistskogo-snaryazheniya-Kiev' => ['de' => 'Bergsteigerausrüstung mieten', 'en' => 'Mountaineering gear rental'],
        'prokat-plyazhnogo-inventarya' => ['de' => 'Strandausrüstung mieten', 'en' => 'Beach gear rental'],
        'prokat-gornykh-lyzh-dlya-detey' => ['de' => 'Kinderski mieten', 'en' => "Kids' ski rental"],
        'prokat-gornykh-lyzh-Kiev' => ['de' => 'Ski mieten', 'en' => 'Downhill ski rental'],
        'prokat-gornolyzhnoy-maski-Kiev' => ['de' => 'Skibrillen mieten', 'en' => 'Ski goggle rental'],
        'prokat-lyzhnykh-palok-Kiev' => ['de' => 'Skistöcke mieten', 'en' => 'Ski pole rental'],
        'prokat-zashchity-dlya-snouborda-Kiev' => ['de' => 'Snowboard-Protektoren mieten', 'en' => 'Snowboard protection rental'],
        'prokat-lyzhnykh-botinok-Kiev' => ['de' => 'Skischuhe mieten', 'en' => 'Ski boot rental'],
        'prokat-shlema-dlya-snouborda-i-lig-Kiev' => ['de' => 'Ski- und Snowboardhelme mieten', 'en' => 'Ski and snowboard helmet rental'],
        'prokat-stolov-dlya-kempinga-Kiev' => ['de' => 'Campingtische mieten', 'en' => 'Camping table rental'],
        'prokat-stulev-dlya-kempinga-Kiev' => ['de' => 'Campingstühle mieten', 'en' => 'Camping chair rental'],
        'arenda-zimnego-spalnika-Kiev' => ['de' => 'Winterschlafsäcke mieten', 'en' => 'Winter sleeping bag rental'],
        'arenda-letnego-spalnika-Kiev' => ['de' => 'Sommerschlafsäcke mieten', 'en' => 'Summer sleeping bag rental'],
        'prokat-zimnikh-palatok-Kiev' => ['de' => 'Winterzelte mieten', 'en' => 'Winter tent rental'],
        'prokat-kempingovykh-palatok-kiev' => ['de' => 'Campingzelte mieten', 'en' => 'Camping tent rental'],
        'ryukzaki-na-prokat-30l' => ['de' => 'Rucksäcke 30 l', 'en' => '30 l backpacks'],
        'ryukzaki-na-prokat-40-litrov' => ['de' => 'Rucksäcke 40 l', 'en' => '40 l backpacks'],
        'ryukzaki-na-prokat-50-litrov' => ['de' => 'Rucksäcke 50 l', 'en' => '50 l backpacks'],
        'ryukzaki-na-prokat-60-litrov' => ['de' => 'Rucksäcke 60 l', 'en' => '60 l backpacks'],
        'ryukzaki-na-prokat-70-litrov' => ['de' => 'Rucksäcke 70 l', 'en' => '70 l backpacks'],
        'ryukzaki-na-prokat-80-litrov' => ['de' => 'Rucksäcke 80 l', 'en' => '80 l backpacks'],
        'ryukzaki-na-prokat-100-litrov' => ['de' => 'Rucksäcke 100 l', 'en' => '100 l backpacks'],
        'ryukzaki-na-prokat-ot-90-litrov' => ['de' => 'Rucksäcke 90 l', 'en' => '90 l backpacks'],
        'prokat-1-mestnih-palatok' => ['de' => '1-Personen-Zelte', 'en' => '1-person tents'],
        'prokat-2-mestnoy-palatki' => ['de' => '2-Personen-Zelte', 'en' => '2-person tents'],
        'prokat-3-mestnih-palatok' => ['de' => '3-Personen-Zelte', 'en' => '3-person tents'],
        'prokat-4-mestnih-palatok' => ['de' => '4-Personen-Zelte', 'en' => '4-person tents'],
        'tenty-shatry' => ['de' => 'Tarps und Pavillons', 'en' => 'Tarps and gazebos'],
        'ryukzaki-na-prokat-dlya-perenoski-detey' => ['de' => 'Kindertragen', 'en' => 'Child carrier backpacks'],
        'ryukzaki-takticheskie-na-prokat-Kyiv' => ['de' => 'Taktische Rucksäcke', 'en' => 'Tactical backpacks'],
        'remont-turisticheskogo-snaryazheniya' => ['de' => 'Ausrüstungsreparatur', 'en' => 'Gear repair'],
    ];

    /**
     * The first 12 published products by `legacy_id` - a rule, not a hand-picked list, so the pilot
     * can be repeated and widened without arguing about which ones were chosen.
     *
     * The MODEL stays as it is written (Bollé Mojo, ISG Sport 504, Tramp Wide): a brand is not
     * translated. What is translated is the thing and the fact that it is for hire.
     *
     * @var array<string, array{de: string, en: string}> product slug => the drafted names
     */
    public const PRODUCTS = [
        'maska-detskaya-na-prokat-alpine-pro-skyfall-kgsb007' => [
            'de' => 'Kinder-Skibrille Alpine Pro Skyfall mieten',
            'en' => "Kids' ski goggles Alpine Pro Skyfall for hire",
        ],
        'maska-bolle-na-prokat-mojo-shiny-black-lemon' => [
            'de' => 'Skibrille Bollé Mojo Shiny Black Lemon mieten',
            'en' => 'Ski goggles Bollé Mojo Shiny Black Lemon for hire',
        ],
        'maska-bolle-shiny-black-clear' => [
            'de' => 'Skibrille Bollé Shiny Black Clear mieten',
            'en' => 'Ski goggles Bollé Shiny Black Clear for hire',
        ],
        'maska-bolle-na-prokat-mojo-shiny-black-vermillon' => [
            'de' => 'Skibrille Bollé Mojo Shiny Black Vermillon mieten',
            'en' => 'Ski goggles Bollé Mojo Shiny Black Vermillon for hire',
        ],
        'chekhol-na-kolesikakh-dlya-lyzhsnouborda-travel-extreme-freeride' => [
            'de' => 'Ski- und Snowboardtasche mit Rollen Travel Extreme FreeRide mieten',
            'en' => 'Wheeled ski and snowboard bag Travel Extreme FreeRide for hire',
        ],
        'chekhol-dlya-2-par-lyzh-travel-extreme-duo' => [
            'de' => 'Skitasche für 2 Paar Ski Travel Extreme DUO mieten',
            'en' => 'Ski bag for two pairs Travel Extreme DUO for hire',
        ],
        'zhenskie-botinki-dlya-begovykh-lyzh-na-prokat-isg-sport-504' => [
            'de' => 'Langlaufschuhe Damen ISG Sport 504 mieten',
            'en' => "Women's cross-country ski boots ISG Sport 504 for hire",
        ],
        'botinki-dlya-begovih-lyzh-na-prokat-Kiev-Ukraine-ISG-Sport-504-man' => [
            'de' => 'Langlaufschuhe Herren ISG Sport 504 mieten',
            'en' => "Men's cross-country ski boots ISG Sport 504 for hire",
        ],
        'snegostupy-tramp-Wide-tra-001' => [
            'de' => 'Schneeschuhe Tramp Wide mieten',
            'en' => 'Snowshoes Tramp Wide for hire',
        ],
        'nakolenniki-tramp-prokat-tra-005' => [
            'de' => 'Knieschoner Tramp TRA-005 mieten',
            'en' => 'Knee pads Tramp TRA-005 for hire',
        ],
        'prokat-rjukzaka-turisticheskogo-terra-incognita-mountain-65' => [
            'de' => 'Trekkingrucksack Terra Incognita Mountain 65 l mieten',
            'en' => 'Trekking backpack Terra Incognita Mountain 65 l for hire',
        ],
        'rjukzak-na-prokat-commandor-Neve-Tornado-50' => [
            'de' => 'Trekkingrucksack Commandor Neve Tornado 50 l mieten',
            'en' => 'Trekking backpack Commandor Neve Tornado 50 l for hire',
        ],
    ];

    public function run(): void
    {
        $written = 0;
        $kept = 0;

        foreach (CatalogueCategory::query()->whereIn('slug', array_keys(self::CATEGORIES))->with('translations')->get() as $category) {
            foreach (self::CATEGORIES[$category->slug] as $locale => $name) {
                $this->write($category, $locale, $name, $written, $kept);
            }
        }

        foreach (CatalogueProduct::query()->whereIn('slug', array_keys(self::PRODUCTS))->with('translations')->get() as $product) {
            foreach (self::PRODUCTS[$product->slug] as $locale => $name) {
                $this->write($product, $locale, $name, $written, $kept);
            }
        }

        $this->command?->info("de/en pilot: {$written} names written, {$kept} left as they were (somebody's own words).");
    }

    /**
     * @param  CatalogueCategory|CatalogueProduct  $record
     */
    private function write($record, string $locale, string $name, int &$written, int &$kept): void
    {
        $row = $record->translations->firstWhere('locale', $locale);

        if ($row === null) {
            $record->translations()->create(['locale' => $locale, 'name' => $name]);
            $written++;

            return;
        }

        if (trim((string) $row->name) === '') {
            $row->update(['name' => $name]);
            $written++;

            return;
        }

        $kept++;
    }
}
