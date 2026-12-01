# A JSON merge patch (RFC 7396) merges a nested object into the stored one:
# `changeEvent` takes `{"schedule": {"capacity": 50}}` without `starts_at`,
# though the contract requires both names of `schedule`, and the stored
# `starts_at` stays as it was. A value that is sent is still judged.

# An event to change.
POST {{host}}/events
Accept: application/json
Content-Type: application/json
{
  "title": "Montreal PHP meetup",
  "city": "Montreal",
  "starts_at": "2026-12-01T19:00:00Z",
  "capacity": 40
}
HTTP 201
[Captures]
event_id: jsonpath "$.id"

# `schedule` without `starts_at`: merged into the stored one, so it passes.
PATCH {{host}}/events/{{event_id}}
Accept: application/json
Content-Type: application/merge-patch+json
{
  "schedule": { "capacity": 50 }
}
HTTP 200
[Asserts]
jsonpath "$.capacity" == 50
jsonpath "$.starts_at" == "2026-12-01T19:00:00.000000Z"
jsonpath "$.title" == "Montreal PHP meetup"

# A value that is sent is judged: `capacity` is at least 1.
PATCH {{host}}/events/{{event_id}}
Accept: application/json
Content-Type: application/merge-patch+json
{
  "schedule": { "capacity": 0 }
}
HTTP 422
[Asserts]
jsonpath "$.errors['schedule.capacity']" exists

# In RFC 7396 `null` removes a key, but the contract does not let `title` be
# `null`, so the request refuses it.
PATCH {{host}}/events/{{event_id}}
Accept: application/json
Content-Type: application/merge-patch+json
{
  "title": null
}
HTTP 422
[Asserts]
jsonpath "$.errors.title" exists
