"""
SmartAssist Random Forest Priority Recommendation Training Script (Objective 5)

Trains a scikit-learn RandomForestClassifier on operational features ONLY:
  - waiting_time_min
  - floor_number
  - item_count
  - estimated_retrieval_min
  - queue_length
  - staff_available

Personal attributes (disability type, age, gender, name) are strictly excluded.
Evaluates against a Majority-Class Baseline using Accuracy, Precision, Recall,
F1-score, Confusion Matrix, and High-as-Low error count.
"""

import json
import numpy as np
import pandas as pd
from sklearn.dummy import DummyClassifier
from sklearn.ensemble import RandomForestClassifier
from sklearn.metrics import accuracy_score, classification_report, confusion_matrix
from sklearn.model_selection import train_test_split


def generate_simulated_scenarios(n_samples: int = 300, seed: int = 42) -> pd.DataFrame:
    rng = np.random.default_rng(seed)
    waiting = rng.uniform(0, 22, n_samples)
    floor = rng.integers(1, 4, n_samples)
    items = rng.integers(1, 7, n_samples)
    queue_len = rng.integers(0, 9, n_samples)
    staff_avail = rng.integers(1, 5, n_samples)
    est_retrieval = 2.0 + floor * 1.5 + items * 0.8 + rng.uniform(0, 2.0, n_samples)

    labels = []
    for w, fl, it, er, ql, sa in zip(waiting, floor, items, est_retrieval, queue_len, staff_avail):
        score = (w * 1.4) + (fl * 2.2) + (it * 1.1) + (er * 0.6) + (ql * 0.5) - (sa * 1.5)
        if w >= 15.0 or score >= 24.0:
            labels.append("High")
        elif w >= 5.0 or fl >= 2 or it >= 3 or score >= 13.0:
            labels.append("Normal")
        else:
            labels.append("Low")

    return pd.DataFrame({
        "waiting_time_min": np.round(waiting, 2),
        "floor_number": floor,
        "item_count": items,
        "estimated_retrieval_min": np.round(est_retrieval, 2),
        "queue_length": queue_len,
        "staff_available": staff_avail,
        "priority_label": labels,
    })


def main() -> None:
    df = generate_simulated_scenarios()
    features = [
        "waiting_time_min",
        "floor_number",
        "item_count",
        "estimated_retrieval_min",
        "queue_length",
        "staff_available",
    ]
    X = df[features]
    y = df["priority_label"]

    X_train, X_test, y_train, y_test = train_test_split(
        X, y, test_size=0.25, random_state=42, stratify=y
    )

    baseline = DummyClassifier(strategy="most_frequent")
    baseline.fit(X_train, y_train)
    baseline_acc = accuracy_score(y_test, baseline.predict(X_test))

    clf = RandomForestClassifier(
        n_estimators=15,
        max_depth=5,
        random_state=42,
        class_weight="balanced",
    )
    clf.fit(X_train, y_train)
    y_pred = clf.predict(X_test)
    rf_acc = accuracy_score(y_test, y_pred)

    classes = ["High", "Normal", "Low"]
    cm = confusion_matrix(y_test, y_pred, labels=classes)
    high_as_low = int(cm[0][2])

    summary = {
        "rf_accuracy": round(float(rf_acc), 4),
        "baseline_accuracy": round(float(baseline_acc), 4),
        "accuracy_gain": round(float(rf_acc - baseline_acc), 4),
        "high_as_low_errors": high_as_low,
        "feature_importance": {
            f: round(float(imp), 4) for f, imp in zip(features, clf.feature_importances_)
        },
        "confusion_matrix": cm.tolist(),
    }

    print("SmartAssist Random Forest Evaluation (Operational Features Only)")
    print(json.dumps(summary, indent=2))
    print("\nClassification Report:\n", classification_report(y_test, y_pred, labels=classes))


if __name__ == "__main__":
    main()
