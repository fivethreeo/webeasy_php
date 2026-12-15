import { createRichTextSanitizer } from "./rich-text.js";
import { projectChanges } from "./content-changes.js";
import QRCode from "qrcode";

const sanitizeShort = createRichTextSanitizer(window, true);
function result(action) {
  try { return JSON.stringify(action()); }
  catch (error) { return JSON.stringify({ error: error.message }); }
}
window.WebeasyGenerator = {
  invitationQR(link) {
    return result(() => {
      const { modules } = QRCode.create(link, { errorCorrectionLevel: "M" });
      const scale = 5, margin = 4;
      const canvas = document.createElement("canvas");
      canvas.width = canvas.height = (modules.size + 2 * margin) * scale;
      const context = canvas.getContext("2d");
      context.fillStyle = "#fff";
      context.fillRect(0, 0, canvas.width, canvas.height);
      context.fillStyle = "#000";
      for (let row = 0; row < modules.size; row++) {
        for (let col = 0; col < modules.size; col++) {
          if (modules.get(row, col)) context.fillRect((col + margin) * scale, (row + margin) * scale, scale, scale);
        }
      }
      return { png: canvas.toDataURL("image/png").split(",")[1] };
    });
  },
  changes(serialized) {
    return result(() => {
      const input = JSON.parse(serialized);
      const newsText = (project) => ({ ...project, news: (project.news ?? []).map((item) => ({
        ...item, content: item.content ?? item.shortContent ?? "", shortContent: sanitizeShort(item.shortContent ?? ""),
      })) });
      return { changes: projectChanges(newsText(input.before), newsText(input.after)) };
    });
  },
};
