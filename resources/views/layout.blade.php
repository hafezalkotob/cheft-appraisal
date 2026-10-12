@extends('account.layouts.account')

@section('title', __('appraisal::ui.title'))

@section('content')
    <div class="ap-portal">
        @yield('appraisal-content')
    </div>
@endsection