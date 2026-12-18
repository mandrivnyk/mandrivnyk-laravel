<?php

namespace App\Filament\Pages;

use App\Access\PowerLayout;
use App\Support\Project\NewProjectGuide;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * docs/tasks/P-383: the instruction for the next project, in the admin where the owner works. It is a HOW-TO
 * (Diátaxis), and that is why it is a page of its own: {@see HowItIsBuilt} is an explanation and stays one.
 *
 * The page does not retell the document, it READS it (docs/architecture/new-project-structure.md), on every request
 * and without a cache, the way {@see Development} shows a card: not one sentence of the instruction lives in this
 * class, the template or the translations, so the volume cannot lie in two places. What the page adds is the
 * snapshot date taken out of the document and the figures counted today beside the figures the document printed,
 * each signed. Three states: no document, no (single) snapshot date, full. See {@see NewProjectGuide}.
 *
 * Writes nothing. Access is the one of the Розробка screen: the power "development" (ADR 0028, ADR 0030 §2).
 */
class NewProjectInstruction extends Page
{
    protected string $view = 'filament.pages.new-project-instruction';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Інструкція нового проекту');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Інструкція нового проекту');
    }

    protected static ?string $slug = 'new-project-instruction';

    /** The group of the Розробка screen, and the entry right after "Як влаштований проєкт" (1001). */
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('Проєкт');
    }

    protected static ?int $navigationSort = 1002;

    public static function canAccess(): bool
    {
        return PowerLayout::opens(auth()->user(), self::class);
    }

    public function getSubheading(): ?string
    {
        return __('Що з нашої будови переноситься в новий проект. Текст читається з документа щоразу, числа — з джерел.');
    }

    /** @return array{state: string, text: ?string, dates: list<string>, date: ?string} */
    public function reading(): array
    {
        return app(NewProjectGuide::class)->reading();
    }

    public function documentPath(): string
    {
        return NewProjectGuide::DOCUMENT;
    }

    /** The document as HTML, escaped and without unsafe links, exactly as the cards are shown on Розробка. */
    public function documentHtml(string $text): HtmlString
    {
        return new HtmlString(Str::markdown($text, ['html_input' => 'escape', 'allow_unsafe_links' => false]));
    }

    /** @return list<array{key: string, label: string, source: string, live: int, snapshot: ?int}> */
    public function figures(?string $text): array
    {
        return app(NewProjectGuide::class)->figures($text);
    }
}
