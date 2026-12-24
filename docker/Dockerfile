FROM golang:1.27-bookworm AS build
WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download
COPY cmd ./cmd
COPY internal ./internal
RUN CGO_ENABLED=0 GOTOOLCHAIN=local go build -trimpath -ldflags "-s -w" -o /out/ ./cmd/...

# Network gateway: the only way out for a job container.
FROM scratch AS relay
COPY --from=build /out/relay /relay
USER 65534:65534
ENTRYPOINT ["/relay"]

# imapsync 2.326, pinned by digest.
FROM gilleslamiral/imapsync:2.326@sha256:ece980cb0fd2806369975d2989a3e8d9fbf28d632cdd45a05961a1e511612ed5 AS job
COPY --from=build /out/jobinit /usr/local/bin/jobinit
USER 65534:65534
ENTRYPOINT ["/usr/local/bin/jobinit"]

FROM docker:29-cli AS runner
COPY --from=build /out/runner /usr/local/bin/runner
ENTRYPOINT ["/usr/local/bin/runner"]

# Lab only: TLS front for the throwaway SmarterMail server.
FROM scratch AS labtls
COPY --from=build /out/labtls /labtls
COPY --from=build /out/labms /labms
ENTRYPOINT ["/labtls"]
