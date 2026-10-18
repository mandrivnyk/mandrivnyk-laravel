{{-- P-312: a static page. Variables: $name (the only h1), $title and $description (P-346: its own, else the
     mask, see PageMeta::staticPage()), $content (html as stored, an inner h1 already an h2). Nothing here may touch the
     park's stock or bookings (ADR 0010). --}}
@extends('sites.prokat.layouts.app', ['title' => $title, 'description' => $description])

@section('content')
    <h1>{{ $name }}</h1>

    <div id="page">{!! $content !!}</div>
@endsection
