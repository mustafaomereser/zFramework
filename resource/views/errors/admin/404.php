@extends('errors.admin.main')

@section('body')
<main class="zf-error">
    <h1>404</h1>
    <p><?= $message ?: 'There is no page at this address.' ?></p>
    <div><a href="/">Back to the home page</a></div>
</main>
@endsection
