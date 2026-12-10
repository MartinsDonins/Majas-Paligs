@props(['text'])
{{-- Staff text is PLAIN text (never HTML): escaped, paragraphs on blank lines, single line breaks kept. --}}
<div {{ $attributes->merge(['class' => 'stack']) }}>
    @foreach (preg_split('/\R{2,}/u', trim((string) $text)) as $paragraph)
        <p class="whitespace-pre-line [overflow-wrap:anywhere]">{{ $paragraph }}</p>
    @endforeach
</div>
