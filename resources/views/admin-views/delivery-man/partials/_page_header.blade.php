<!-- Page Header -->
        <div class="page-header">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                <div class="d-flex gap-2 mb-0">
                    <div class="page-header-icon">
                        <img src="{{ asset('public/assets/admin/img/delivery-man.png') }}" class="w--26" alt="">
                    </div>
                    <div>
                        <h1 class="page-header-title text-break mb-1">
                            <span class="text-dark">
                                {{ translate('messages.deliveryman_preview') }}
                            </span>
                        </h1>

                        <p class="mb-0 fs-12">{{ translate('messages.Join at') }} {{ \App\CentralLogics\Helpers::time_date_format($deliveryMan?->created_at) }}
                        </p>
                    </div>
                </div>

                @if ($deliveryMan?->application_status != 'approved')
                    <div class="btn-container">
                        <a class="btn btn-primary text-capitalize font-weight-medium fs-12" data-toggle="tooltip"
                            data-placement="top" data-original-title="{{ translate('messages.edit') }}"
                            href="{{ route('admin.users.delivery-man.edit', [$deliveryMan['id']]) }}">
                            <i class="tio-edit"></i>
                            {{ translate('messages.edit-information') }}
                        </a>

                        @if ($deliveryMan?->application_status != 'denied')
                            <a class="btn btn-danger text-capitalize font-weight-medium request-alert fs-12"
                                data-url="{{ route('admin.users.delivery-man.application', [$deliveryMan['id'], 'denied']) }}"
                                data-message="{{ translate('messages.you_want_to_deny_this_application') }}"
                                href="javascript:">
                                {{ translate('messages.reject') }}
                            </a>
                        @endif

                        <a class="btn btn-success text-capitalize font-weight-medium request-alert fs-12"
                            data-url="{{ route('admin.users.delivery-man.application', [$deliveryMan['id'], 'approved']) }}"
                            data-message="{{ translate('messages.you_want_to_approve_this_application') }}"
                            href="javascript:">
                            {{ translate('messages.approve') }}
                        </a>
                    </div>
                @endif
            </div>
@push('script_2')
    <script>
        "use strict";

        // The Approve / Reject buttons rendered above live on every tab of the
        // delivery man preview page (info, order list, transaction, disbursement,
        // loyalty point, referral earn, conversations). The handler therefore has
        // to live with the buttons, in this partial — when it lived in
        // info.blade.php only the Info tab worked and the same buttons on the
        // other six tabs were dead: no dialog, no request, nothing at all.
        //
        // The binding is delegated so it also covers buttons that arrive with
        // AJAX-rendered content (the conversations tab).
        //
        // Do not name this function `request_alert`: layouts/admin/app.blade.php
        // declares a global `request_alert()` that navigates with
        // `location.href` (a GET). These routes are POST-only, so a GET falls
        // through to the fallback route and silently lands on the dashboard with
        // HTTP 200 — it looks like it worked and writes nothing. Two plain
        // function declarations in global scope collide and the last one to
        // execute wins, so a same-named local override is not reliable.
        $(document).on('click', '.request-alert', function () {
            let url = $(this).data('url');
            let message = $(this).data('message');
            postRequestAlert(url, message);
        });

        function postRequestAlert(url, message) {
            Swal.fire({
                title: '{{ translate('messages.are_you_sure') }}',
                text: message,
                type: 'warning',
                showCancelButton: true,
                cancelButtonColor: 'default',
                confirmButtonColor: '#FC6A57',
                cancelButtonText: '{{ translate('messages.no') }}',
                confirmButtonText: '{{ translate('messages.yes') }}',
                reverseButtons: true
            }).then((result) => {
                if (result.value) {
                    // These routes are POST-only (CSRF protected), so submit a form
                    // instead of navigating with a GET.
                    $('<form>', { method: 'POST', action: url })
                        .append($('<input>', {
                            type: 'hidden',
                            name: '_token',
                            value: $('meta[name="csrf-token"]').attr('content')
                        }))
                        .appendTo('body')
                        .get(0).submit();
                }
            })
        }
    </script>
@endpush
