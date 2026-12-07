class CustomerNotification {
  final int id;
  final String title;
  final String body;
  final String? readAt;

  CustomerNotification({
    required this.id,
    required this.title,
    required this.body,
    this.readAt,
  });

  bool get isRead => readAt != null;

  factory CustomerNotification.fromJson(Map<String, dynamic> json) {
    return CustomerNotification(
      id: json['id'] as int,
      title: json['title'] as String,
      body: json['body'] as String,
      readAt: json['read_at'] as String?,
    );
  }
}
