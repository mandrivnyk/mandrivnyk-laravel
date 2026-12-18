{{--
    P-209: a banner above every admin page while migrations wait. Inline styles: the panel loads no Tailwind
    utilities (ADR 0019) and a banner is not worth a stylesheet. No comments inside HTML attributes.
--}}
<div style="border: 1px solid #b45309; background: #fffbeb; color: #78350f; padding: 0.75rem 1rem; margin-bottom: 1rem; border-radius: 0.5rem; font-size: 0.875rem;" role="alert" data-pending-migrations="{{ count($names) }}">
    <strong>{{ __('Ненакочених міграцій: :count.', ['count' => count($names)]) }}</strong>
    {{ __('Екрани, що спираються на них, поки не працюватимуть: таблиці ще немає. Накочує їх людина, лише з --path.') }}
    <ul style="margin: 0.5rem 0 0 1.25rem; list-style: disc;">
        @foreach ($names as $name)
            <li>{{ $name }}</li>
        @endforeach
    </ul>
</div>
