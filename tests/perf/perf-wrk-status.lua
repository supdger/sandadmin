local thread_number = 0
local threads = {}

function setup(thread)
  thread_number = thread_number + 1
  thread:set("id", thread_number)
  table.insert(threads, thread)
end

function init(args)
  status_counts = {}
  expected_responses = 0
  unexpected_responses = 0
end

function response(status, headers, body)
  local key = "s" .. tostring(status)
  status_counts[key] = (status_counts[key] or 0) + 1
  if status == expected_status then
    expected_responses = expected_responses + 1
  else
    unexpected_responses = unexpected_responses + 1
  end
end

function done(summary, latency, requests)
  local total_counts = {}
  local expected_total = 0
  local unexpected_total = 0
  for index, thread in ipairs(threads) do
    local counts = thread:get("status_counts") or {}
    for key, count in pairs(counts) do
      total_counts[key] = (total_counts[key] or 0) + count
    end
    expected_total = expected_total + (thread:get("expected_responses") or 0)
    unexpected_total = unexpected_total + (thread:get("unexpected_responses") or 0)
  end

  local keys = {}
  for key in pairs(total_counts) do
    table.insert(keys, key)
  end
  table.sort(keys)
  local encoded_counts = {}
  for index, key in ipairs(keys) do
    table.insert(encoded_counts, string.format("%q:%d", key, total_counts[key]))
  end

  print(string.format(
    '{"requests":%d,"duration_us":%d,"connect_errors":%d,"read_errors":%d,"write_errors":%d,"timeout_errors":%d,"expected_status":%d,"expected_responses":%d,"unexpected_responses":%d,"status_count_total":%d,"status_counts":{%s}}',
    summary.requests,
    summary.duration,
    summary.errors.connect,
    summary.errors.read,
    summary.errors.write,
    summary.errors.timeout,
    expected_status,
    expected_total,
    unexpected_total,
    expected_total + unexpected_total,
    table.concat(encoded_counts, ",")
  ))
end
