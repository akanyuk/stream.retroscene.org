FROM alpine:3.22

# Alpine's nginx and nginx-rtmp packages are built together, so the module
# always matches the nginx ABI. This container is the local stand's RTMP
# ingest: the test ffmpeg publishes into it and it writes HLS for the main
# nginx container.
RUN apk add --no-cache nginx nginx-mod-rtmp

COPY nginx.conf /etc/nginx/nginx.conf

EXPOSE 1935 8099
CMD ["nginx", "-g", "daemon off;"]
