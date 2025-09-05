import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../models/qr_login_state.dart';
import '../services/auth_service.dart';


final qrLoginProvider = StateNotifierProvider<QrLoginNotifier, QrLoginState>((ref) {
  return QrLoginNotifier(ref.read(authServiceProvider));
});

class QrLoginNotifier extends StateNotifier<QrLoginState> {
  final AuthService _authService;

  QrLoginNotifier(this._authService) : super(QrLoginState(isLoading: true)) {
    createChallenge();
  }

  final String webSessionId = 'tab-${DateTime.now().millisecondsSinceEpoch}';

  Future<void> createChallenge() async {
    state = state.copyWith(
      challengeId: null,
      qrPayload: null,
      verified: false,
      isLoading: true,
    );

    try {
      final j = await _authService.createChallenge(webSessionId);
      state = state.copyWith(
        challengeId: j['challenge_id'] as String?,
        qrPayload: j['qr_payload'] as String?,
        isLoading: false,
      );
      _pollStatus();
    } catch (e) {
      state = state.copyWith(isLoading: false);
    }
  }

  Future<void> _pollStatus() async {
    if (state.challengeId == null) return;

    while (state.verified == false) {
      await Future.delayed(const Duration(seconds: 2));
      try {
        final j = await _authService.pollStatus(state.challengeId!);
        final status = j['status'] as String?;

        if (status == 'VERIFIED') {
          state = state.copyWith(verified: true);
          return;
        } else if (status == 'EXPIRED') {
          createChallenge();
          return;
        }
      } catch (e) {
        // Silent error handling
      }
    }
  }
}
