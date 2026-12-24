#!/usr/bin/env bash
# Development helper: every tool runs inside Docker, nothing is installed on the host.
set -euo pipefail
cd "$(dirname "$0")"
GO_IMAGE="golang:1.27-bookworm"
run() {
  docker run --rm -u "$(id -u):$(id -g)" \
    -e HOME=/tmp -e GOCACHE=/src/.cache/build -e GOMODCACHE=/src/.cache/mod \
    -e GOTOOLCHAIN=local -e CGO_ENABLED=0 -e GOFLAGS=-trimpath \
    -v "$PWD":/src -w /src "$GO_IMAGE" "$@"
}
case "${1:-}" in
  test)   shift; run go test ./... "$@" ;;
  vet)    run go vet ./... && run go vet -tags e2e ./test/... ;;
  tidy)   run go mod tidy ;;
  fmt)    run gofmt -l -w cmd internal test ;;
  images)
    docker build -q -f docker/Dockerfile --target relay -t mp-relay:dev .
    docker build -q -f docker/Dockerfile --target job -t mp-job:dev .
    docker build -q -f docker/Dockerfile --target runner -t mp-runner:dev .
    docker build -q -f docker/Dockerfile --target labtls -t mp-labtls:dev . ;;
  e2e)
    shift
    if [ -n "$(docker ps -q --filter label=com.docker.compose.project=mailportage --filter label=com.docker.compose.service=runner)" ]; then
      echo "Stop the local service first (docker compose stop runner): both clean up copy containers." >&2; exit 1
    fi
    "$0" images
    run go test -c -tags e2e -o dist/e2e.test ./test/e2e
    # The test program drives Docker: it needs the socket. Development host only.
    docker run --rm -e LOG_DIR -e KEEP_LAB ${LOG_DIR:+-v "$LOG_DIR:$LOG_DIR"} -v /var/run/docker.sock:/var/run/docker.sock \
      -v "$PWD/dist/e2e.test":/e2e.test:ro -v "$PWD":/src:ro docker:29-cli /e2e.test -test.v -test.timeout 40m "$@" ;;
  web)
    # Web application tests, with a throwaway PostgreSQL.
    shift
    docker build -q -f docker/web.Dockerfile --target base -t mp-web:dev . >/dev/null
    docker rm -f mp-test-db >/dev/null 2>&1 || true
    docker network create mp-test >/dev/null 2>&1 || true
    docker run -d --name mp-test-db --label mp.lab=1 --network mp-test --tmpfs /var/lib/postgresql \
      -e POSTGRES_PASSWORD=x -e POSTGRES_DB=mailportage -e MP_DB_APP_PASSWORD=app -e MP_DB_ADMIN_PASSWORD=admin \
      -e MP_DB_RUNNER_PASSWORD=runner -e MP_DB_OWNER_PASSWORD=owner \
      -v "$PWD/docker/postgres":/docker-entrypoint-initdb.d:ro postgres:18-alpine >/dev/null
    for _ in $(seq 60); do docker exec mp-test-db pg_isready -h 127.0.0.1 -q && break; sleep 0.5; done
    code=0
    docker run --rm --network mp-test -u "$(id -u):$(id -g)" -e HOME=/tmp -e DB_HOST=mp-test-db -e MP_DB_APP_PASSWORD=app \
      -e MP_DB_ADMIN_PASSWORD=admin -e MP_DB_OWNER_PASSWORD=owner -v "$PWD":/src -w /src/web mp-web:dev \
      php vendor/bin/phpunit "$@" || code=$?
    docker rm -f mp-test-db >/dev/null; docker network rm mp-test >/dev/null
    exit $code ;;
  clean)
    docker ps -aq --filter label=mp.role | xargs -r docker rm -f
    docker ps -aq --filter label=mp.lab | xargs -r docker rm -f -v
    docker network ls -q --filter label=mp.role | xargs -r docker network rm
    docker network ls -q --filter label=mp.lab | xargs -r docker network rm ;;
  *) echo "usage: $0 test|vet|tidy|fmt|images|e2e|web|clean" >&2; exit 2 ;;
esac
