@props(['at'])
@php($names = ['route', 'prepare', 'accounts', 'test', 'launch'])
<ol class="steps">
@foreach ($names as $i => $step)<li @class(['on' => $i + 1 === $at, 'done' => $i + 1 < $at]) @if ($i + 1 === $at) aria-current="step" @endif>{{ __("migrations.step_$step") }}</li>@endforeach
<li class="n" aria-hidden="true">{{ __('migrations.step_of', ['n' => $at, 'name' => __('migrations.step_'.$names[$at - 1])]) }}</li>
</ol>
