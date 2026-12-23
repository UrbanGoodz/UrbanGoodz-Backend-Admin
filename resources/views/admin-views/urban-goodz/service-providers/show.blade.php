@extends('layouts.admin.app')

@section('title', translate('Service Provider Details'))

@section('content')
    <div class="content container-fluid">
        <div class="page-header">
            <div class="row align-items-center">
                <div class="col-sm mb-sm-0">
                    <h1 class="page-header-title">{{ $provider->business_name }}</h1>
                    <p class="text-muted mb-0" style="color: #6c757d !important;">{{ $provider->contact_name }} &middot; {{ $provider->email }}</p>
                </div>
                <div class="col-sm-auto">
                    <a href="{{ route('admin.urban-goodz.service-providers.edit', $provider->id) }}" class="btn btn--primary">
                        <i class="tio-edit"></i> {{ translate('Edit') }}
                    </a>
                    <a href="{{ route('admin.urban-goodz.service-providers.index') }}" class="btn btn--secondary">{{ translate('Back') }}</a>
                </div>
            </div>
        </div>

        @if($errors->any())
            <div class="alert alert-danger">
                @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
            </div>
        @endif

        <div class="row g-3 mb-4">
            <div class="col-md-3 col-6">
                <div class="card">
                    <div class="card-body text-center py-3">
                        <h5 class="mb-0">
                            <span class="badge badge-soft-{{ $provider->is_verified ? 'success' : 'secondary' }}">
                                {{ $provider->is_verified ? translate('Verified') : translate('Unverified') }}
                            </span>
                        </h5>
                        <small class="text-muted" style="color: #6c757d !important;">{{ translate('Verification') }}</small>
                    </div>
                </div>
            </div>
            <div class="col-md-3 col-6">
                <div class="card">
                    <div class="card-body text-center py-3">
                        <h5 class="mb-0">
                            <span class="badge badge-soft-{{ $provider->is_active ? 'success' : 'danger' }}">
                                {{ $provider->is_active ? translate('Active') : translate('Inactive') }}
                            </span>
                        </h5>
                        <small class="text-muted" style="color: #6c757d !important;">{{ translate('Status') }}</small>
                    </div>
                </div>
            </div>
            <div class="col-md-3 col-6">
                <div class="card">
                    <div class="card-body text-center py-3">
                        <h6 class="mb-0">{{ $provider->service_category ?? '-' }}</h6>
                        <small class="text-muted" style="color: #6c757d !important;">{{ translate('Category') }}</small>
                    </div>
                </div>
            </div>
            <div class="col-md-3 col-6">
                <div class="card">
                    <div class="card-body text-center py-3">
                        <h6 class="mb-0">{{ $provider->phone ?? '-' }}</h6>
                        <small class="text-muted" style="color: #6c757d !important;">{{ translate('Phone') }}</small>
                    </div>
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0">{{ translate('Details') }}</h5>
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-6">
                        <p><strong>{{ translate('Slug') }}:</strong> <code>{{ $provider->slug }}</code></p>
                        <p><strong>{{ translate('Email') }}:</strong> {{ $provider->email ?? '-' }}</p>
                        <p><strong>{{ translate('Phone') }}:</strong> {{ $provider->phone ?? '-' }}</p>
                    </div>
                    <div class="col-md-6">
                        <p><strong>{{ translate('Description') }}:</strong></p>
                        <p>{{ $provider->description ?? '-' }}</p>
                        <p><strong>{{ translate('Service Areas') }}:</strong></p>
                        @if(is_array($provider->service_areas) && count($provider->service_areas))
                            <div>
                                @foreach($provider->service_areas as $area)
                                    <span class="badge badge-soft-info">{{ $area }}</span>
                                @endforeach
                            </div>
                        @else
                            <span class="text-muted">-</span>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        @php($approval = $provider->approval_status ?? 'pending')
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="mb-0">{{ translate('Approval') }}</h5>
                <span class="badge badge-soft-{{ ['approved' => 'success', 'pending' => 'warning'][$approval] ?? 'danger' }}">{{ translate(ucfirst($approval)) }}</span>
            </div>
            <div class="card-body">
                <p class="text-muted">{{ translate('Approving also verifies the provider, so customers can find them. Suspending or rejecting hides them and blocks the app for providers with no store.') }}</p>
                @if($outstanding)
                    <p><strong>{{ translate('Still to set up') }}:</strong>
                        @foreach($outstanding as $step)
                            <span class="badge badge-soft-warning">{{ translate(\Illuminate\Support\Str::headline($step)) }}</span>
                        @endforeach
                    </p>
                @endif
                @php($actions = array_filter([
                    'approved' => $approval !== 'approved' || !$provider->is_verified ? 'Approve' : null,
                    'rejected' => $approval === 'pending' ? 'Reject' : null,
                    'suspended' => $approval === 'approved' ? 'Suspend' : null,
                ]))
                {{-- One form each: the admin theme disables the clicked button on submit, which drops its value. --}}
                <div class="d-flex flex-wrap" style="gap: .5rem;">
                    @foreach($actions as $status => $label)
                        <form action="{{ route('admin.urban-goodz.service-providers.approval', $provider->id) }}" method="POST">
                            @csrf
                            <input type="hidden" name="status" value="{{ $status }}">
                            <button type="submit" class="btn {{ $status === 'approved' ? 'btn--primary' : 'btn-outline-danger' }}">{{ translate($label) }}</button>
                        </form>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><h5 class="mb-0">{{ translate('Vendor app login') }}</h5></div>
            <div class="card-body">
                @if($provider->vendor)
                    <p><strong>{{ translate('Signs in as') }}:</strong> {{ $provider->vendor->email }}</p>
                @endif
                @if($hasStore)
                    <p class="text-muted mb-0">{{ translate('This provider also owns a store. Change the password from the store page.') }}</p>
                @else
                    <form action="{{ route('admin.urban-goodz.service-providers.login', $provider->id) }}" method="POST">
                        @csrf
                        @if($provider->vendor)
                            <div class="form-group" style="max-width: 360px;">
                                <label class="input-label">{{ translate('New password') }}</label>
                                <input type="password" name="password" class="form-control" autocomplete="new-password" required>
                                <small class="text-muted">{{ translate('At least 8 characters with upper and lower case, a number and a symbol') }}</small>
                            </div>
                            <button type="submit" class="btn btn--primary">{{ translate('Set password') }}</button>
                        @else
                            <p class="text-muted">{{ translate('No login yet. Create one so this provider can use the Vendor app without a store.') }}</p>
                            @include('admin-views.urban-goodz.service-providers._login-fields')
                            <button type="submit" class="btn btn--primary">{{ translate('Create login') }}</button>
                        @endif
                    </form>
                @endif
            </div>
        </div>
    </div>
@endsection
