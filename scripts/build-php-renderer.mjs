import "./build-native-renderer.mjs";
import { spawnSync } from "node:child_process";
import { rendererFlags } from "./renderer-sources.mjs";

const result = spawnSync(process.env.CC || "cc", [
  ...rendererFlags, "shared/renderer/test-main.c",
  "dist/renderer/native-lib/libwebeasy.a", "-lm", "-o", "dist/renderer/webeasy",
], { stdio: "inherit" });
process.exit(result.status ?? 1);
