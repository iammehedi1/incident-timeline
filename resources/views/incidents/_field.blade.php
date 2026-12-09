@php($bag = $bag ?? 'default')
@php($err = $errors->getBag($bag)->first($name))
<div class="field {{ $class ?? '' }}">
    <label for="{{ $id ?? $name }}">{{ $label }}</label>
    @if (!empty($hint))<small id="{{ $id ?? $name }}-hint">{{ $hint }}</small>@endif
    @if (!empty($textarea))
        <textarea id="{{ $id ?? $name }}" name="{{ $name }}" @if(!empty($max)) maxlength="{{ $max }}" @endif @if($err) aria-invalid="true" aria-describedby="{{ $id ?? $name }}-error" @endif>{{ old($name, $value ?? '') }}</textarea>
    @else
        <input id="{{ $id ?? $name }}" name="{{ $name }}" type="text" value="{{ old($name, $value ?? '') }}" @if(!empty($max)) maxlength="{{ $max }}" @endif @if($err) aria-invalid="true" aria-describedby="{{ $id ?? $name }}-error" @endif>
    @endif
    @if ($err)<p class="error" id="{{ $id ?? $name }}-error">{{ $err }}</p>@endif
</div>
