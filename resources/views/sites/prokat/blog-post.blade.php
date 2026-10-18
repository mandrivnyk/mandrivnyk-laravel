{{-- P-360: $jsonLd, the page's structured-data blocks (see the controller). P-320: a blog post. Variables: $heading (the post title, the only h1), $date, $datetime,
     $content (html as stored, an inner h1 already an h2), $indexHref. There is no comment list and
     no comment form: legacy's ten comments are all deleted. Nothing here may touch the park's stock
     or bookings (ADR 0010). --}}
@extends('sites.prokat.layouts.app', ['title' => $title, 'description' => $description])

@include('sites.prokat.partials.json-ld', ['blocks' => $jsonLd])

@section('content')
    <article class="post" role="main">
        <h1>{{ $heading }}</h1>
        @if ($datetime)
            <div class="credentials"><time datetime="{{ $datetime }}">{{ $date }}</time></div>
        @endif
        <div class="text">{!! $content !!}</div>
    </article>
@endsection
