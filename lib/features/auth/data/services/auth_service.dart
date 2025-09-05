// lib/features/auth/data/services/auth_service.dart
import 'dart:convert';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import '../../utils/constant.dart';

class AuthService {
  Future<Map<String, dynamic>> createChallenge(String webSessionId) async {
    final url = '$apiBaseUrl?e=qr.new';
    final res = await http.post(
      Uri.parse(url),
      headers: {'Content-Type': 'application/json'},
      body: jsonEncode({'web_session_id': webSessionId}),
    );
    return jsonDecode(res.body) as Map<String, dynamic>;
  }

  Future<Map<String, dynamic>> pollStatus(String challengeId) async {
    final url = '$apiBaseUrl?e=qr.status&c=${Uri.encodeComponent(challengeId)}';
    final res = await http.get(Uri.parse(url));
    return jsonDecode(res.body) as Map<String, dynamic>;
  }
}

final authServiceProvider = Provider((ref) => AuthService());