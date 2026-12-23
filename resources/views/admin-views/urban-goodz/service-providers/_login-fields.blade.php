<div class="row">
    <div class="col-md-4">
        <div class="form-group">
            <label class="input-label">{{ translate('Login email') }}</label>
            <input type="email" name="login_email" class="form-control" maxlength="100" autocomplete="off" value="{{ old('login_email') }}">
        </div>
    </div>
    <div class="col-md-4">
        <div class="form-group">
            <label class="input-label">{{ translate('Login phone') }}</label>
            <input type="text" name="login_phone" class="form-control" maxlength="20" autocomplete="off" value="{{ old('login_phone') }}">
        </div>
    </div>
    <div class="col-md-4">
        <div class="form-group">
            <label class="input-label">{{ translate('Password') }}</label>
            <input type="password" name="password" class="form-control" autocomplete="new-password">
            <small class="text-muted">{{ translate('At least 8 characters with upper and lower case, a number and a symbol') }}</small>
        </div>
    </div>
</div>
