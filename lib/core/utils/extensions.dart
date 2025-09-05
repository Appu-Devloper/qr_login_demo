// lib/core/utils/extensions.dart
// Placeholder for future extensions
extension StringExtensions on String {
  String capitalize() => isEmpty ? this : this[0].toUpperCase() + substring(1);
}