<script>
    currentModal.find('.modal-title').addClass('w-100');
    currentModal.find('.modal-dialog').css('max-width', '420px');
    modalTitle(currentModal, `
        <div class="nav nav-pills" role="tablist">
            <div class="nav-item" style="flex: auto;" role="presentation">
                <button class="nav-link active w-100" data-bs-toggle="pill" data-bs-target="#tab-signin" type="button"
                    role="tab" aria-selected="true">
                    {{ _l('lang.signin') }}
                </button>
            </div>
            <div class="nav-item" style="flex: auto;" role="presentation">
                <button class="nav-link w-100" data-bs-toggle="pill" data-bs-target="#tab-signup" type="button" role="tab">
                    {{ _l('lang.signup') }}
                </button>
            </div>
        </div>    
    `);
</script>
<div class="modal-body pt-1">
    <div class="tab-content">
        <div class="tab-pane fade show active" id="tab-signin" role="tabpanel" aria-labelledby="pills-home-tab">
            <form id="signin-form">
                {!! csrf() !!}
                <div class="mb-3">
                    <label class="form-label" for="auth-1">{{ _l('lang.email') }}</label>
                    <input type="email" class="form-control" name="email" id="auth-1" autocomplete="email" required>
                </div>
                <div>
                    <label class="form-label" for="auth-2">{{ _l('lang.password') }}</label>
                    <input type="password" class="form-control" name="password" id="auth-2" autocomplete="current-password" required>
                </div>

                <div class="form-check my-3">
                    <input type="checkbox" name="keep-logged-in" id="keep-logged-in" class="form-check-input">
                    <label class="form-check-label" for="keep-logged-in">{{ _l('lang.keep-logged-in') }}</label>
                </div>

                <div>
                    <button type="submit"
                        class="btn btn-primary w-100">{{ _l('lang.signin') }}</button>
                </div>
            </form>
        </div>

        <div class="tab-pane fade" id="tab-signup" role="tabpanel" aria-labelledby="pills-profile-tab">
            <form id="signup-form">
                {!! csrf() !!}
                <div class="mb-3">
                    <label class="form-label" for="auth-3">{{ _l('lang.username') }}</label>
                    <input type="text" class="form-control" name="username" id="auth-3" autocomplete="username" required>
                </div>

                <div class="mb-3">
                    <label class="form-label" for="auth-4">{{ _l('lang.email') }}</label>
                    <input type="email" class="form-control" name="email" id="auth-4" autocomplete="email" required>
                </div>

                <div class="row">
                    <div class="col-6">
                        <div>
                            <label class="form-label" for="auth-5">{{ _l('lang.password') }}</label>
                    <input type="password" class="form-control" name="password" id="auth-5" autocomplete="new-password" required>
                        </div>
                    </div>
                    <div class="col-6">
                        <div>
                            <label class="form-label" for="auth-6">{{ _l('lang.re-password') }}</label>
                    <input type="password" class="form-control" name="re-password" id="auth-6" autocomplete="new-password" required>
                        </div>
                    </div>
                </div>

                <div class="form-check my-3">
                    <input type="checkbox" name="terms" id="terms" class="form-check-input">
                    <label class="form-check-label" for="terms">{{ _l('lang.terms') }}</label>
                </div>

                <div>
                    <button type="submit"
                        class="btn btn-primary w-100">{{ _l('lang.signup') }}</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
    $('#signin-form').sbmt((form, btn) => {
        $.core.btn.spin(btn);
        $.post(`{{ route('sign-in') }}`, $.core.SToA(form), e => {
            if (!e.status) {
                $.core.btn.unset(btn);
            } else {
                currentModal.modal('hide');
                $.system.loadAuthContent();
            }
            $.showAlerts(e.alerts);
        });
    });

    $('#signup-form').sbmt((form, btn) => {
        $.core.btn.spin(btn);
        $.post(`{{ route('sign-up') }}`, $.core.SToA(form), e => {
            if (!e.status) $.core.btn.unset(btn);
            else currentModal.reopen();
            $.showAlerts(e.alerts);
        });
    });
</script>