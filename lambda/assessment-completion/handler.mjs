const supportedVersion = 1;

function validateCompletionEvent(event) {
  if (
    event === null ||
    typeof event !== "object" ||
    Array.isArray(event) ||
    Object.keys(event).sort().join(",") !== [
      "assessment_id",
      "assessment_version_id",
      "completed_at",
      "completion_type",
      "event_id",
      "event_type",
      "result_revision",
      "schema_version",
      "submission_id",
    ].sort().join(",") ||
    event.event_type !== "assessment.completed" ||
    event.schema_version !== supportedVersion ||
    typeof event.event_id !== "string" ||
    typeof event.completed_at !== "string" ||
    !Number.isInteger(event.submission_id) ||
    event.submission_id < 1 ||
    !Number.isInteger(event.assessment_id) ||
    event.assessment_id < 1 ||
    !Number.isInteger(event.assessment_version_id) ||
    event.assessment_version_id < 1 ||
    !Number.isInteger(event.result_revision) ||
    event.result_revision < 1 ||
    !["automated", "manual_review"].includes(event.completion_type) ||
    Number.isNaN(Date.parse(event.completed_at))
  ) {
    throw new TypeError("Unsupported or malformed assessment completion event");
  }
}

export async function handler(sqsEvent) {
  const batchItemFailures = [];

  for (const record of sqsEvent.Records ?? []) {
    try {
      const event = JSON.parse(record.body);
      validateCompletionEvent(event);
      const correlationId = record.messageAttributes?.correlation_id?.stringValue ?? null;
      console.log(JSON.stringify({
        timestamp: new Date().toISOString(),
        severity: "info",
        service: "assessment-completion-lambda",
        environment: process.env.APP_ENV ?? "production",
        version: process.env.APP_VERSION ?? "unknown",
        level: "info",
        event: "assessment_completion_observed",
        correlation_id: correlationId,
        correlation_available: correlationId !== null,
        request_id: record.messageId ?? null,
        outcome: "success",
        submission_id: event.submission_id,
        assessment_id: event.assessment_id,
        assessment_version_id: event.assessment_version_id,
        result_revision: event.result_revision,
        completion_type: event.completion_type,
      }));
    } catch (error) {
      console.warn(JSON.stringify({
        timestamp: new Date().toISOString(),
        severity: "warning",
        service: "assessment-completion-lambda",
        environment: process.env.APP_ENV ?? "production",
        version: process.env.APP_VERSION ?? "unknown",
        level: "warn",
        event: "assessment_completion_rejected",
        correlation_id: record.messageAttributes?.correlation_id?.stringValue ?? null,
        correlation_available: record.messageAttributes?.correlation_id?.stringValue != null,
        request_id: record.messageId ?? null,
        outcome: "failure",
        failure_type: error instanceof SyntaxError ? "invalid_json" : "invalid_event",
      }));
      batchItemFailures.push({ itemIdentifier: record.messageId });
    }
  }

  return { batchItemFailures };
}

export { validateCompletionEvent };
