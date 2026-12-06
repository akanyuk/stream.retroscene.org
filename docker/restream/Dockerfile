FROM alpine:3.22

# The supervisor script itself is bind-mounted from the repository so the
# local sidecar runs exactly the deployed script.
RUN apk add --no-cache ffmpeg bash

ENTRYPOINT ["/bin/bash", "/usr/local/bin/stream-restream.sh"]
