FROM mcr.microsoft.com/dotnet/sdk:10.0 AS build
WORKDIR /src

COPY src/LTIDemo.Grading.Api/LTIDemo.Grading.Api.csproj src/LTIDemo.Grading.Api/
RUN dotnet restore src/LTIDemo.Grading.Api/LTIDemo.Grading.Api.csproj
COPY src/LTIDemo.Grading.Api/ src/LTIDemo.Grading.Api/
RUN dotnet publish src/LTIDemo.Grading.Api/LTIDemo.Grading.Api.csproj \
    --configuration Release \
    --no-restore \
    --output /app/publish

FROM mcr.microsoft.com/dotnet/aspnet:10.0 AS runtime
RUN apt-get update \
    && apt-get install --yes --no-install-recommends curl \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY --from=build /app/publish .
ENV ASPNETCORE_HTTP_PORTS=8080
EXPOSE 8080
USER $APP_UID
HEALTHCHECK --interval=10s --timeout=3s --start-period=10s --retries=3 \
    CMD curl --fail --silent http://127.0.0.1:8080/health/ready || exit 1
ENTRYPOINT ["dotnet", "LTIDemo.Grading.Api.dll"]
