import assert from "node:assert/strict";
import test from "node:test";
import { handler } from "./handler.mjs";

const completion = (overrides = {}) => ({
  event_id: "8a19c6e7-f418-431d-8cb8-8cb5dbe602ba",
  event_type: "assessment.completed",
  schema_version: 1,
  completion_type: "automated",
  submission_id: 12,
  assessment_id: 3,
  assessment_version_id: 4,
  result_revision: 1,
  completed_at: "2026-11-29T18:00:00.000Z",
  ...overrides,
});

test("valid event is logged with identifiers and no batch failures", async () => {
  const messages = [];
  const originalLog = console.log;
  console.log = (message) => messages.push(JSON.parse(message));
  try {
    const result = await handler({
      Records: [{ messageId: "message-1", body: JSON.stringify(completion()) }],
    });

    assert.deepEqual(result, { batchItemFailures: [] });
    assert.equal(messages.length, 1);
    assert.equal(messages[0].correlation_id, null);
    assert.equal(messages[0].correlation_available, false);
    assert.equal(messages[0].result_revision, 1);
    assert.equal(JSON.stringify(messages[0]).includes("student answer"), false);
  } finally {
    console.log = originalLog;
  }
});

test("mixed batch reports only malformed and unsupported records for retry", async () => {
  const result = await handler({
    Records: [
      { messageId: "ok", body: JSON.stringify(completion()) },
      { messageId: "bad-json", body: "{" },
      { messageId: "bad-version", body: JSON.stringify(completion({ schema_version: 2 })) },
      { messageId: "extra-field", body: JSON.stringify(completion({ answer: "must not be present" })) },
    ],
  });

  assert.deepEqual(result, {
    batchItemFailures: [
      { itemIdentifier: "bad-json" },
      { itemIdentifier: "bad-version" },
      { itemIdentifier: "extra-field" },
    ],
  });
});

test("duplicate events are processed at least once without persistent deduplication", async () => {
  const messages = [];
  const originalLog = console.log;
  console.log = (message) => messages.push(JSON.parse(message));
  try {
    const body = JSON.stringify(completion());
    const result = await handler({
      Records: [
        { messageId: "first", body },
        { messageId: "duplicate", body },
      ],
    });

    assert.deepEqual(result, { batchItemFailures: [] });
    assert.equal(messages.length, 2);
    assert.equal(messages[0].correlation_id, messages[1].correlation_id);
  } finally {
    console.log = originalLog;
  }
});

test("message attributes preserve a durable correlation id", async () => {
  const messages = [];
  const originalLog = console.log;
  console.log = (message) => messages.push(JSON.parse(message));
  try {
    await handler({
      Records: [{
        messageId: "message-3",
        messageAttributes: {
          correlation_id: { stringValue: "8a19c6e7-f418-431d-8cb8-8cb5dbe602ba" },
        },
        body: JSON.stringify(completion()),
      }],
    });

    assert.equal(messages[0].correlation_id, "8a19c6e7-f418-431d-8cb8-8cb5dbe602ba");
    assert.equal(messages[0].correlation_available, true);
  } finally {
    console.log = originalLog;
  }
});
