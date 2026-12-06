{{--
    "How trust rises" inside the wizard (⚡mining): a disclosure with the short explanation of settings/opponents #trust,
    instead of a link that left the wizard (the owner, 2026-12-06). Own styled (R11): no native marker, a chevron.

    @var string $label the summary
    @var string $text the explanation
    @var string $test data-test of the disclosure
    @var string $summaryClass the summary's look (a link, a chip or a secondary button)
    @var bool $floating the panel floats under the summary instead of opening in the flow
--}}
<details @class(['group min-w-0', 'relative' => $floating]) data-test="{{ $test }}">
    <summary class="{{ $summaryClass }} cursor-pointer list-none [&::-webkit-details-marker]:hidden">
        {{ $label }}<x-icon name="chevron-down" :size="14" class="shrink-0 transition-transform duration-150 group-open:rotate-180 motion-reduce:transition-none" />
    </summary>
    <p @class(['m-0 max-w-[68ch] text-[13px] leading-snug text-ink-2',
               'absolute top-full left-0 z-20 mt-1 w-[min(320px,calc(100vw-32px))] rounded-[4px] border border-line bg-card p-3 shadow-ring' => $floating,
               'mt-2' => ! $floating]) data-test="{{ $test }}-text">{{ $text }}</p>
</details>
