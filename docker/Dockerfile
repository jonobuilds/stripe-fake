# The local server as an image, with nothing else in it. The build context has a folder for each processor, amd64 and arm64, with the
# files of the npm package for it. CONTRIBUTING.md says how to make one.

# Passes on Ctrl+C and "docker stop", which the first program of a container does not get otherwise.
FROM scratch AS tini-amd64
ADD --chmod=755 --checksum=sha256:c5b0666b4cb676901f90dfcb37106783c5fe2077b04590973b885950611b30ee https://github.com/krallin/tini/releases/download/v0.19.0/tini-static-amd64 /tini

FROM scratch AS tini-arm64
ADD --chmod=755 --checksum=sha256:eae1d3aa50c48fb23b8cbdf4e369d0910dfc538566bfd09df89a774aa84a48b9 https://github.com/krallin/tini/releases/download/v0.19.0/tini-static-arm64 /tini

FROM tini-${TARGETARCH} AS tini

FROM scratch
ARG TARGETARCH
LABEL org.opencontainers.image.source="https://github.com/jonobuilds/stripe-fake" \
      org.opencontainers.image.documentation="https://jonobuilds.github.io/stripe-fake/guide/docker" \
      org.opencontainers.image.description="A local server that behaves like Stripe, for tests in any language. Experimental." \
      org.opencontainers.image.licenses="MIT"
COPY --from=tini /tini /tini
ADD --checksum=sha256:e5f46bca81266bdd511cf08018d66866870531794569c04f9b45f50dd23c28b0 https://raw.githubusercontent.com/krallin/tini/v0.19.0/LICENSE /licenses/LICENSE-tini
COPY ${TARGETARCH}/LICENSE ${TARGETARCH}/LICENSE-stripe-php ${TARGETARCH}/NOTICES /licenses/
COPY --chmod=755 ${TARGETARCH}/stripe-fake /stripe-fake
USER 65534:65534
EXPOSE 12111
HEALTHCHECK --interval=5s --timeout=5s --start-period=10s --start-interval=250ms CMD ["/stripe-fake", "--host=0.0.0.0", "--health"]
# A later option replaces an earlier one, so another --url can follow.
ENTRYPOINT ["/tini", "--", "/stripe-fake", "--host=0.0.0.0", "--url=http://localhost:12111"]
