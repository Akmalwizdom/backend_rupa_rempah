import { defineRailway, github, project, service } from "railway/iac";
// This repository manages only its own resources in the environment. Other
// repositories export their own partial name.
// See https://docs.railway.com/infrastructure-as-code#multi-repo-projects
export const partial = "backend_rupa_rempah";
export default defineRailway(() => {
  const backend_rupa_rempah = service("backend_rupa_rempah", {
    source: github("Akmalwizdom/backend_rupa_rempah", { branch: "main", checkSuites: false }),
    build: { buildEnvironment: "V3", builder: "DOCKERFILE", dockerfilePath: "Dockerfile" },
    healthcheck: "/api/health.php",
    healthcheckTimeout: 30,
    replicas: { "sin": 1 },
    networking: { privateNetworkEndpoint: "backendruparempah" },
  });

  return project("accurate-embrace", {
    variables: { managed: false },
    resources: [backend_rupa_rempah],
  });
});
