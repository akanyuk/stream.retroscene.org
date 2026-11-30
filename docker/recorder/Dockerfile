FROM alpine:3.22

RUN apk add --no-cache ffmpeg

COPY entrypoint.sh /entrypoint.sh
COPY record-cut.sh /usr/local/bin/record-cut

RUN chmod +x /entrypoint.sh /usr/local/bin/record-cut

ENTRYPOINT ["/entrypoint.sh"]
