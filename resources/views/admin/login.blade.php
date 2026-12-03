<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login Admin — Ketut Surya Putra &amp; Partners</title>
    <link rel="icon" href="{{ asset('images/logo.png') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/admin/loginadmin.css') }}">
</head>
<body>
    <main>
        <div class="box">
            <div class="box-login">
                <h2>Admin Login</h2>

                @if (session('error'))
                    <div class="error-message" role="alert">
                        {{ session('error') }}
                    </div>
                @endif

                @if ($errors->any())
                    <div class="error-message" role="alert">
                        {{ $errors->first() }}
                    </div>
                @endif

                <form action="{{ route('admin.login.submit') }}" method="POST">
                    @csrf

                    <div class="input-email">
                        <span><i class='bx bx-envelope'></i></span>
                        <input
                            type="email"
                            id="email"
                            name="email"
                            value="{{ old('email') }}"
                            placeholder=" "
                            required
                            autofocus
                        >
                        <label for="email">Email</label>
                    </div>

                    <div class="input-password">
                        <span><i class='bx bx-lock-alt'></i></span>
                        <input
                            type="password"
                            id="password"
                            name="password"
                            required
                        >
                        <label for="password">Password</label>
                    </div>

                    <button type="submit" class="login-button">Masuk</button>
                </form>
            </div>
        </div>
    </main>
</body>
</html>
