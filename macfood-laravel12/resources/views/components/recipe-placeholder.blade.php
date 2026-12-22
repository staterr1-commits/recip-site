@props(['seed' => '', 'label' => null])
{{-- No image: a neutral placeholder. Nothing is drawn that could look like the dish. --}}
<div {{ $attributes->merge(['class' => 'mf-ph']) }} role="img" aria-label="{{ $label ? 'No image yet for '.$label : 'No image yet' }}">
    <svg viewBox="0 0 24 24" stroke-width="1.5" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="10" r="2"/><path d="m21 16-5-5-8 8"/></svg>
    <div><b>No image yet</b><br><span>Images are shown only with a licence and permission.</span></div>
</div>
