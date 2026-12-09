FROM alpine:3.22

RUN apk add --no-cache ffmpeg

COPY entrypoint.sh /usr/local/bin/stream-publish
RUN chmod +x /usr/local/bin/stream-publish

ENTRYPOINT ["/usr/local/bin/stream-publish"]
