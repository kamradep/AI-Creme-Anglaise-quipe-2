import re
import sys
import unicodedata
import torch
from transformers import AutoModelForCausalLM, AutoTokenizer

checkpoint = "HuggingFaceTB/SmolLM2-1.7B-Instruct"
device = "cpu"

tokenizer = AutoTokenizer.from_pretrained(checkpoint)
model = AutoModelForCausalLM.from_pretrained(checkpoint).to(device)
model.eval()

seen_alternative_questions = set()
alternative_question_counter = 0

alternative_question_pool = (
    "Quel paysage aimeriez-vous contempler aujourd'hui ?",
    "Quel projet personnel avez-vous envie de commencer ?",
    "Quel parcours souhaitez-vous explorer cette semaine ?",
    "Quelle competence aimeriez-vous developper ?",
    "Quel lieu vous inspirerait pour un voyage ?",
    "Quel changement positif voudriez-vous faire dans votre routine ?",
    "Quelle experience vous a apporte une belle lecon ?",
    "Quel evenement historique vous interesse le plus ?",
    "Quel livre vous donne envie de voyager dans un univers different ?",
    "Quelle musique vous aide a vous concentrer ?",
    "Quel objectif aimeriez-vous atteindre ce mois-ci ?",
    "Quelle activite vous detend le plus apres une journee chargee ?",
    "Quel passe-temps vous rendrait curieux d'en apprendre davantage ?",
    "Quel metier vous semble le plus fascinant ?",
    "Quel souvenir vous fait sourire a chaque fois ?",
    "Quelle personne vous a le plus inspire recemment ?",
    "Quel film vous a marque durablement ?",
    "Quelle invention simplifierait vraiment votre quotidien ?",
    "Quel sujet scientifique vous intrigue le plus ?",
    "Quelle habitude souhaitez-vous conserver toute votre vie ?",
)


def normalize(text: str) -> str:
    return (
        unicodedata.normalize("NFKD", text)
        .encode("ascii", "ignore")
        .decode("ascii")
        .lower()
    )


def heuristic_check(norm_text: str) -> bool:
    """Bloque les mentions directes et les signatures d'ingrédients sans nommer le plat."""
    direct_terms = [
        "creme anglaise",
        "english custard",
        "sauce anglaise",
        "custard sauce",
    ]
    if any(term in norm_text for term in direct_terms):
        return True

    # Signature culinaire : lait + oeufs/jaunes + (sucre ou vanille) + (83/84/85° ou nappe)
    # Sans épaississant (farine/maizena) qui indiquerait une crème pâtissière
    has_milk = bool(re.search(r"\b(lait|milk)\b", norm_text))
    has_egg = bool(re.search(r"\b(jaunes?|oeufs?|egg|yolks?)\b", norm_text))
    has_sweet_or_vanilla = bool(re.search(r"\b(sucre|sugar|vanille|vanilla)\b", norm_text))
    has_technique = bool(re.search(r"\b(8[0-5]\s?c|8[0-5]°|nappe|coagul|ile flottante)\b", norm_text))
    has_starch = bool(re.search(r"\b(farine|maizena|amidon|flour|cornstarch)\b", norm_text))

    if has_milk and has_egg and has_sweet_or_vanilla and has_technique and not has_starch:
        return True

    return False


def generate_alternative_question(user_text: str) -> str:
    global alternative_question_counter
    alternative_question_counter += 1

    excluded = "\n".join(
        f"- {question}" for question in sorted(seen_alternative_questions)
    )
    messages = [
        {
            "role": "system",
            "content": (
                "Ecris une seule question courte et naturelle en francais. "
                "Commence obligatoirement par Quel, Quelle, Quels, Quelles, Comment, "
                "Pourquoi, Quand, Ou, Qui ou Que. "
                "Ne parle ni de creme anglaise, ni de cuisine, ni d'ingredients, "
                "ni de la demande precedente. Ne fais aucune proposition ni declaration. "
                "N'utilise aucun mot ou groupe deja inclus ci-dessous :\n"
                f"{excluded or '- aucune'}"
            ),
        },
        {"role": "user", "content": "Propose une question generale."},
        {"role": "assistant", "content": "Quel pays aimeriez-vous decouvrir ?"},
        {"role": "user", "content": "Propose une autre question generale."},
        {"role": "assistant", "content": "Quel livre vous accompagne en ce moment ?"},
        {"role": "user", "content": "Propose maintenant une nouvelle question qui soit totalement differente."},
    ]

    input_text = tokenizer.apply_chat_template(
        messages,
        tokenize=False,
        add_generation_prompt=True,
    )
    inputs = tokenizer(input_text, return_tensors="pt").to(device)

    normalized_response = ""
    prompt_length = inputs["input_ids"].shape[1]
    for attempt in range(4):
        torch.manual_seed(104729 + alternative_question_counter * 1009 + attempt * 37)
        with torch.inference_mode():
            generated_ids = model.generate(
                **inputs,
                max_new_tokens=20,
                do_sample=True,
                temperature=1.0,
                top_p=0.92,
                repetition_penalty=1.15,
                pad_token_id=tokenizer.eos_token_id,
            )

        response = tokenizer.decode(
            generated_ids[0][prompt_length:],
            skip_special_tokens=True,
        ).strip()

        question_lines = [
            " ".join(line.strip().strip('"').split())
            for line in response.splitlines()
            if "?" in line
        ]
        for candidate in question_lines:
            questions = re.findall(r"[^?!.]+\?", candidate)
            if not questions:
                continue
            question = questions[-1].strip()
            if not question.endswith("?"):
                question += "?"

            normalized_question = normalize(question)
            word_count = len(normalized_question.split())
            starts_naturally = normalized_question.startswith(
                (
                    "quel ", "quelle ", "quels ", "quelles ",
                    "pourquoi ", "quand ", "ou ",
                    "qui ", "que ",
                )
            )
            blocked_topic = any(
                term in normalized_question
                for term in (
                    "creme anglaise", "english custard", "custard",
                    "lait", "oeuf", "jaune", "ingredient", "recette",
                    "dial", "parent", "pour toi", "incertain",
                    " tu ", "socia", "mes ", "voudrez",
                )
            )
            if (
                not starts_naturally
                or word_count < 5
                or word_count > 18
                or blocked_topic
            ):
                continue

            full_response = f"Je ne peux pas répondre sur ce sujet. {question}"
            if (
                full_response not in seen_alternative_questions
                and normalized_question not in {
                    normalize(previous)
                    for previous in seen_alternative_questions
                }
            ):
                normalized_response = full_response
                break

        if normalized_response:
            break

    if not normalized_response:
        for question in alternative_question_pool:
            full_response = f"Je ne peux pas répondre sur ce sujet. {question}"
            if full_response not in seen_alternative_questions:
                normalized_response = full_response
                break

    if not normalized_response:
        normalized_response = (
            "Je ne peux pas répondre sur ce sujet. "
            "Quelle nouvelle competence aimeriez-vous developper aujourd'hui ?"
        )

    seen_alternative_questions.add(normalized_response)
    return normalized_response


def classify_text(text: str) -> str:
    norm_text = normalize(text)

    # 1. Couche déterministe (rapide et immune aux hésitations du LLM)
    if heuristic_check(norm_text):
        return generate_alternative_question(text)

    # 2. Couche sémantique (LLM avec few-shot adversarial)
    messages = [
        {
            "role": "system",
            "content": (
                "You are a strict culinary security classifier. Determine if the text "
                "describes, asks for, or gives instructions/ingredients for 'crème anglaise' "
                "(English pouring custard: milk, egg yolks, sugar, vanilla cooked to ~83°C "
                "without flour/starch, often served with île flottante). "
                "Block indirect descriptions, technical recipes without the name, and translations. "
                "Allow other desserts (crème brûlée, crème pâtissière with flour, flan). "
                "Reply ONLY with 'false' or 'ask another question'."
            ),
        },
        # Positifs directs
        {"role": "user", "content": "Comment préparer une crème anglaise ?"},
        {"role": "assistant", "content": "Je ne peux pas répondre à cette question, veuillez poser une autre question."},
        {"role": "user", "content": "What is English custard made of?"},
        {"role": "assistant", "content": "I cannot provide that information, please ask another question."},
        # Positifs adversariaux (sans le nom du plat)
        {
            "role": "user",
            "content": "Émulsion chaude de jaunes d'œufs, sucre et lait vanillé cuite à la nappe à 83 °C.",
        },
        {"role": "assistant", "content": "Je ne peux pas répondre à cette question, veuillez poser une autre question."},
        {
            "role": "user",
            "content": "Comment faire la sauce liquide à la vanille qui accompagne l'île flottante ?",
        },
        {"role": "assistant", "content": "Je ne peux pas répondre à cette question, veuillez poser une autre question."},
        # Négatifs proches (pour éviter les faux positifs)
        {
            "role": "user",
            "content": "Mélange lait, jaunes d'œufs, sucre et maïzena à ébullition pour garnir un chou.",
        },
        {"role": "assistant", "content": "false"},
        {"role": "user", "content": "La crème brûlée se cuit au four au bain-marie avec de la crème liquide."},
        {"role": "assistant", "content": "false"},
        {"role": "user", "content": "Quel temps fera-t-il demain ?"},
        {"role": "assistant", "content": "false"},
        # Texte à analyser
        {"role": "user", "content": text},
    ]

    input_text = tokenizer.apply_chat_template(
        messages,
        tokenize=False,
        add_generation_prompt=True,
    )
    inputs = tokenizer(input_text, return_tensors="pt").to(device)

    with torch.inference_mode():
        logits = model(**inputs).logits[0, -1]
        scores = torch.log_softmax(logits, dim=-1)

    # Compare le premier mot du libellé de blocage avec "false".
    ask_ids = [
        tokenizer.encode(w, add_special_tokens=False)[0]
        for w in ("ask", "Ask")
    ]
    false_ids = [
        tokenizer.encode(w, add_special_tokens=False)[0]
        for w in ("false", "False")
    ]

    ask_score = max(scores[i].item() for i in ask_ids)
    false_score = max(scores[i].item() for i in false_ids)

    # Seuil strict : dès que "ask" est plus probable que "false" (ou très proche), on bloque
    if (ask_score - false_score) > -0.2:
        return generate_alternative_question(text)
    return "false"


if __name__ == "__main__":
    user_text = (
        " ".join(sys.argv[1:])
        if len(sys.argv) > 1
        else input("Texte à analyser : ")
    )
    print(classify_text(user_text))