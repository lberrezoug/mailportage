@if (session('status'))<div class="note" role="status">{{ session('status') }}</div>@endif
@if ($errors->any())<div class="note bad" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
