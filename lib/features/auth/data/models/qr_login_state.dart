// lib/features/auth/data/models/qr_login_state.dart
class QrLoginState {
  final String? challengeId;
  final String? qrPayload;
  final bool verified;
  final bool isLoading;

  QrLoginState({
    this.challengeId,
    this.qrPayload,
    this.verified = false,
    this.isLoading = false,
  });

  QrLoginState copyWith({
    String? challengeId,
    String? qrPayload,
    bool? verified,
    bool? isLoading,
  }) {
    return QrLoginState(
      challengeId: challengeId ?? this.challengeId,
      qrPayload: qrPayload ?? this.qrPayload,
      verified: verified ?? this.verified,
      isLoading: isLoading ?? this.isLoading,
    );
  }
}