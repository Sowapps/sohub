# @author Florent HAZARD <f.hazard@sowapps.com>
FROM python:3.14-slim
RUN pip install --no-cache-dir --no-compile numpy==2.5.5 sherpa-onnx==2.0.4 && useradd --system --uid 10001 speech
COPY --chmod=0444 server.py /server.py
USER 10001
CMD ["python", "-IBu", "/server.py"]
