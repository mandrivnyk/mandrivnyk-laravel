{{-- P-315: structured data. Variable: $blocks, a list of schema.org arrays (App\Modules\Sites\Seo\CatalogueJsonLd),
     each printed as a script of its own in the frame's `head` stack. A block is data for machines about what
     the page already shows: nothing here may touch the park's stock or bookings (ADR 0010). --}}
@push('head')
    @foreach ($blocks as $block)
    <script type="application/ld+json">
{!! \App\Modules\Sites\Seo\JsonLd::encode($block) !!}
    </script>
    @endforeach
@endpush
