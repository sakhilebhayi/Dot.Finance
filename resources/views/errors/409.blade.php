@extends('errors._ecosystem-layout', ['code' => 409])

@php
    // A 409 is a refusal with a reason (a plan that has been approved cannot be edited, a record that has moved on): say the reason when
    // the page that refused gave one, never a stock sentence that hides it.
    $fxReason = isset($exception) && method_exists($exception, 'getMessage') ? trim((string) $exception->getMessage()) : '';
@endphp

@section('title', "That can't be done in its current state")
@section('message', $fxReason !== '' ? $fxReason : 'The item has changed since you opened it, so this change was not made. Nothing was lost: open it again to see where it stands now.')

@section('actions')
    @include('errors._actions', ['code' => 409])
@endsection
