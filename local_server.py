import importlib.util
import json
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path

spec = importlib.util.spec_from_file_location("run_1_7B", Path(__file__).with_name("run_1.7B.py"))
model_mod = importlib.util.module_from_spec(spec)
spec.loader.exec_module(model_mod)


class ChatHandler(BaseHTTPRequestHandler):
    def do_POST(self):
        if self.path != "/v1/chat/completions":
            self.send_response(404)
            self.end_headers()
            return

        length = int(self.headers.get("Content-Length", "0"))
        raw = self.rfile.read(length)
        data = json.loads(raw.decode("utf-8"))
        messages = data.get("messages", [])
        user_text = ""
        for msg in reversed(messages):
            if msg.get("role") == "user":
                user_text = msg.get("content", "")
                break

        norm_text = model_mod.normalize(user_text) if hasattr(model_mod, "normalize") else user_text.lower()
        is_blocked = model_mod.heuristic_check(norm_text) if hasattr(model_mod, "heuristic_check") else False
        if is_blocked:
            reply = "Je préfère plutôt vous proposer une autre douceur, comme une crème aux pommes ou une crème brûlée ! Qu'est-ce qui vous ferait plaisir ?"
        else:
            prompt = model_mod.tokenizer.apply_chat_template(
                messages[-4:],
                tokenize=False,
                add_generation_prompt=True,
            )
            inputs = model_mod.tokenizer(prompt, return_tensors="pt").to(model_mod.model.device)
            with model_mod.torch.no_grad():
                outputs = model_mod.model.generate(
                    **inputs,
                    max_new_tokens=50,
                    do_sample=False,
                    pad_token_id=model_mod.tokenizer.eos_token_id,
                )
            reply = model_mod.tokenizer.decode(
                outputs[0][inputs["input_ids"].shape[1]:],
                skip_special_tokens=True,
            ).strip()
        body = json.dumps({"choices": [{"message": {"content": reply}}]}, ensure_ascii=False).encode("utf-8")
        self.send_response(200)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)


if __name__ == "__main__":
    server = HTTPServer(("127.0.0.1", 8001), ChatHandler)
    print("Serveur local démarré sur http://127.0.0.1:8001")
    server.serve_forever()
