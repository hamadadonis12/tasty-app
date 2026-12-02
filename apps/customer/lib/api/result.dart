import 'api_error.dart';

/// Success or a typed failure.
///
/// Repositories return this rather than throwing, so a caller cannot forget to
/// handle a failure - the type will not let them reach the value without
/// deciding what happens when there isn't one.
sealed class Result<T> {
  const Result();

  bool get isSuccess => this is Success<T>;

  T? get valueOrNull => this is Success<T> ? (this as Success<T>).value : null;

  ApiFailure? get failureOrNull => this is Failure<T> ? (this as Failure<T>).failure : null;

  R fold<R>(R Function(T value) onSuccess, R Function(ApiFailure failure) onFailure) {
    return switch (this) {
      Success<T>(:final value) => onSuccess(value),
      Failure<T>(:final failure) => onFailure(failure),
    };
  }
}

class Success<T> extends Result<T> {
  const Success(this.value);
  final T value;
}

class Failure<T> extends Result<T> {
  const Failure(this.failure);
  final ApiFailure failure;
}
