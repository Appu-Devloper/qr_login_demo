# QR Login Demo

A Flutter-based QR login system for secure authentication, integrated with a web-based binding page.

## Folder Structure
- `/lib`: Dart source code
  - `/features/auth`: Authentication feature
    - `/data`: Models, providers, services
    - `/presentation`: Screens and widgets
    - `/utils`: Feature-specific constants
  - `/core`: Shared app-wide code
- `/assets`: Images and other static assets
- `/web`: Web files (e.g., bind.html)

## Setup
1. Install Flutter and dependencies: `flutter pub get`
2. Ensure backend serves `bind.html` at `https://${domain}/auth_user/bind.html`
3. Add company logo to `/assets/images/logo.png`
4. Run: `flutter run`

## Dependencies
- flutter_riverpod: ^2.5.1
- animate_do: ^3.3.4
- qr_flutter: ^4.1.0
- http: ^1.2.2