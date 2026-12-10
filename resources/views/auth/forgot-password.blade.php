@extends('layouts.app')

@section('title', 'Reset password | Urban Focus')
@section('meta_robots', 'noindex, nofollow')

@section('content')
<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-5">
            <div class="checkout-card">
                <h1 class="h4 fw-bold mb-3 text-center">Reset your password</h1>
                <p class="text-muted small">Enter the email on your Urban Focus account. If it matches, we will send a reset link.</p>
                @if(session('status'))
                    <div class="alert alert-success" role="status">{{ session('status') }}</div>
                @endif
                <form method="POST" action="{{ route('password.email') }}">
                    @csrf
                    <div class="mb-3">
                        <label class="form-label" for="email">Email</label>
                        <input id="email" type="email" name="email" class="form-control @error('email') is-invalid @enderror" value="{{ old('email') }}" required autofocus>
                        @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <button type="submit" class="btn btn-primary w-100">Email reset link</button>
                </form>
                <p class="text-center mt-3 mb-0 small"><a href="{{ route('login') }}">Back to login</a></p>
            </div>
        </div>
    </div>
</div>
@endsection
