{{-- P-320: the index of a blog. Variables: $heading (the only h1), $posts (title, href, date,
     datetime, text as stored, cut, label). The text is printed as stored. No comments are listed
     and none can be left. Nothing here may touch the park's stock or bookings (ADR 0010). --}}
@extends('sites.prokat.layouts.app', ['title' => $title, 'description' => $description])

@section('content')
    <h1>{{ $heading }}</h1>

    <div id="post-stream" role="main">
        @foreach ($posts as $post)
            <section class="post">
                <h3><a href="{{ $post['href'] }}">{{ $post['title'] }}</a></h3>
                @if ($post['datetime'])
                    <div class="credentials"><time datetime="{{ $post['datetime'] }}">{{ $post['date'] }}</time></div>
                @endif
                <div class="text">
                    {!! $post['text'] !!}
                    @if ($post['cut'])
                        <a href="{{ $post['href'] }}">{{ $post['label'] ?: __('sites.blog.continue') }}</a>
                    @endif
                </div>
            </section>
        @endforeach
    </div>
@endsection
