@extends('layouts.app')

@section('title', 'Dashboard')

@section('breadcrumb')
    <span class="breadcrumb-separator">/</span>
    <span class="breadcrumb-current">Dashboard</span>
@endsection

@section('content')
<div data-dashboard>
    <p class="dashboard-feedback" data-dashboard-feedback role="status" hidden></p>
    @include('dashboard.content')
</div>
@endsection
