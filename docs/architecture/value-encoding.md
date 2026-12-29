# typed-v1

TypedValueEncoder emits one ASCII tag, four unsigned big-endian bytes of payload length, then the exact payload. Tag s (73 hex) preserves arbitrary PHP string bytes including NUL, invalid UTF-8, UUID text and whitespace. Tag i (69 hex) uses decimal ASCII with a minus only for negative integers and no redundant zeros. Integer 1 is 690000000131 and string "1" is 730000000131. Empty string is 7300000000.

Four bytes keep the frame compact while covering payloads up to 2^32−1 bytes. Reject larger values or lengths above PHP_INT_MAX−5 before packing. Callers must still budget memory for input and output. Encoding takes linear time and space. Reject every other type including booleans and Stringable with InvalidArgumentException. No automatic normalization or coercion.

Use a new ID for any representation change. Composite encoding is deferred. Ordinary PHP arrays can already have lost duplicate keys or coerced numeric keys before the encoder sees them. A future codec needing duplicate detection must accept ordered pairs before map construction and specify canonical key ordering and framing.
